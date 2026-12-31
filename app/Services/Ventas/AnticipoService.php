<?php

namespace App\Services\Ventas;

use App\Enums\EstadoComprobante;
use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Enums\TipoComprobante;
use App\Enums\UnidadMedida;
use App\Models\AnticipoAplicacion;
use App\Models\Comprobante;
use App\Models\Pedido;
use App\Services\Facturacion\BajaService;
use App\Services\Facturacion\EmisionService;
use App\Support\Permisos;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Advances of an order: each one is its own invoice or receipt, and the final document deducts them.
 * An advance is "used" while the document that deducts it is numbered, not rejected, not voided and not
 * fully credited by accepted credit notes.
 */
class AnticipoService
{
    private const ACEPTADOS = [EstadoComprobante::Aceptado, EstadoComprobante::Observado];

    private const CAIDOS = [EstadoComprobante::Rechazado, EstadoComprobante::Anulado];

    /**
     * Orders whose advances this document touches. Read it BEFORE the issuing transaction: inside it the
     * orders must be locked before any plain read, or MySQL keeps showing the data as it was before the wait.
     *
     * @return array<int, int>
     */
    public function pedidosImplicados(Comprobante $c): array
    {
        $anticipos = $c->anticiposAplicados()->pluck('anticipo_id')->push($c->comprobante_referencia_id)->filter();

        return Comprobante::query()->whereIn('id', $anticipos)->pluck('pedido_anticipo_id')
            ->push($c->pedido_anticipo_id)
            ->push(Pedido::query()->where('comprobante_id', $c->id)->value('id'))
            ->filter()->unique()->sort()->values()->all();
    }

    /** Serialises everything that spends or returns the advances of these orders. */
    public function bloquearPedidos(array $ids): void
    {
        if ($ids !== []) {
            Pedido::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /** Draft advance invoice or receipt for part of an order. */
    public function crear(Pedido $pedido, TipoComprobante $tipo, int $serieId, mixed $monto): Comprobante
    {
        $empresa = $pedido->empresa;
        Permisos::exigir(Permiso::EmitirVentas, $empresa);

        $borrador = app(BorradorComprobante::class);
        $serie = $borrador->serie($empresa, $tipo, $serieId);
        $monto = BigDecimal::of((string) $monto)->toScale(2, RoundingMode::HalfUp);
        $this->exigir($monto->isPositive(), 'monto', 'El anticipo debe ser mayor a cero.');

        return DB::transaction(function () use ($empresa, $pedido, $serie, $monto) {
            // Locked: two advances at once cannot go past the order total
            $p = Pedido::query()->lockForUpdate()->findOrFail($pedido->id);
            $this->exigir($p->convertible(), 'pedido', "El {$p->codigo} ya no admite anticipos.");
            $this->exigirTipo($p, $serie->tipo_comprobante);

            $afectaciones = $p->items->pluck('tipo_afectacion_igv')->unique();
            $this->exigir($afectaciones->count() === 1 && ! $afectaciones->first()->esGratuito(), 'pedido',
                'Por ahora los anticipos requieren que todo el pedido tenga el mismo tipo de IGV.');

            $comprometido = $this->comprometido($p, soloEmitidos: false);
            $this->exigir($comprometido->plus($monto)->isLessThan($p->total), 'monto',
                "Los anticipos deben sumar menos que el total del pedido ({$p->total}); ya hay {$comprometido->toScale(2)}.");

            $comprobante = $empresa->comprobantes()->create([
                'cliente_id' => $p->cliente_id,
                'serie_id' => $serie->id,
                'tipo_comprobante' => $serie->tipo_comprobante,
                'serie' => $serie->serie,
                'fecha_emision' => today(),
                'moneda' => $p->moneda,
                'forma_pago' => 'Contado',
                'medio_pago' => MedioPago::Efectivo,
                'estado' => EstadoComprobante::Borrador,
                'es_anticipo' => true,
                'pedido_anticipo_id' => $p->id,
                'user_id' => auth()->id(),
            ]);
            $comprobante->items()->create([
                'descripcion' => "Anticipo del pedido {$p->codigo}",
                'unidad_medida' => UnidadMedida::Servicio,
                'cantidad' => 1,
                'precio_unitario' => (string) $monto,
                'tipo_afectacion_igv' => $afectaciones->first(),
                'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
            ]);

            return app(EmisionService::class)->recalcular($comprobante);
        }, attempts: 3);
    }

    /** Adds one advance to a draft, or explains why it cannot be used there. */
    public function aplicar(Comprobante $final, Comprobante $anticipo): AnticipoAplicacion
    {
        $motivo = $this->motivoNoAplicable($final, $anticipo);
        $this->exigir($motivo === null, 'anticipos', (string) $motivo);

        $item = $anticipo->items()->firstOrFail();

        return $final->anticiposAplicados()->updateOrCreate(['anticipo_id' => $anticipo->id], [
            'tipo_afectacion_igv' => $item->tipo_afectacion_igv,
            'valor' => $item->valor_venta,
            'igv' => $item->igv,
            'total' => $item->total,
        ]);
    }

    public function motivoNoAplicable(Comprobante $final, Comprobante $anticipo): ?string
    {
        $numero = $anticipo->numero;

        return match (true) {
            $anticipo->empresa_id !== $final->empresa_id => 'El anticipo pertenece a otra empresa.',
            ! $anticipo->es_anticipo || $final->es_anticipo || $final->tipo_comprobante->esNota() => "{$numero} no se puede descontar en este comprobante.",
            $anticipo->cliente_id !== $final->cliente_id => "El anticipo {$numero} es de otro cliente.",
            $anticipo->moneda !== $final->moneda => "El anticipo {$numero} está en otra moneda.",
            $anticipo->tipo_comprobante !== $final->tipo_comprobante => "El anticipo {$numero} es una {$anticipo->tipo_comprobante->getLabel()}: el comprobante final debe ser del mismo tipo.",
            ! in_array($anticipo->estado, self::ACEPTADOS, true) => "El anticipo {$numero} todavía no está aceptado por SUNAT.",
            $this->acreditado($anticipo)->isPositive() => "El anticipo {$numero} tiene una nota de crédito.",
            app(BajaService::class)->bajaActiva($anticipo) !== null => "El anticipo {$numero} tiene una baja en curso.",
            $this->usadoEn($anticipo, excluir: $final->id) !== null => "El anticipo {$numero} ya se aplicó en otro comprobante.",
            default => null,
        };
    }

    /** The issued, standing document that deducted this advance. */
    public function usadoEn(Comprobante $anticipo, ?int $excluir = null): ?Comprobante
    {
        return Comprobante::query()
            ->whereIn('id', AnticipoAplicacion::query()->where('anticipo_id', $anticipo->id)->select('comprobante_id'))
            ->whereNotNull('correlativo')
            ->whereNotIn('estado', self::CAIDOS)
            ->when($excluir, fn ($q, $id) => $q->whereKeyNot($id))
            ->get()
            ->first(fn (Comprobante $d) => ! $this->anuladoPorNotas($d));
    }

    /**
     * Lines of a credit note over a document that deducted advances: what it billed, so each line shrinks
     * in proportion. Voiding it and then each advance credits the whole order exactly once.
     *
     * @param  array<string, array<string, mixed>>  $lineas  keyed "item-{id}", as the form holds them
     * @return array<string, array<string, mixed>>
     */
    public function lineasNetas(Comprobante $referencia, array $lineas): array
    {
        $items = $referencia->items->keyBy(fn ($i) => 'item-'.$i->id);

        foreach ($referencia->anticiposAplicados->groupBy(fn ($a) => $a->tipo_afectacion_igv->value) as $tipo => $filas) {
            $delTipo = $items->filter(fn ($i) => $i->tipo_afectacion_igv->value === (string) $tipo);
            $bruto = $delTipo->reduce(fn (BigDecimal $s, $i) => $s->plus($i->total), BigDecimal::zero());
            $pendiente = $neto = $bruto->minus($filas->reduce(fn (BigDecimal $s, $a) => $s->plus($a->total), BigDecimal::zero()));

            foreach ($delTipo as $clave => $item) {
                // The last line takes the rounding left over
                $importe = $clave === $delTipo->keys()->last() ? $pendiente
                    : BigDecimal::of($item->total)->multipliedBy($neto)->dividedBy($bruto, 2, RoundingMode::HalfUp);
                $pendiente = $pendiente->minus($importe);

                $cantidad = BigDecimal::of($item->cantidad);
                $precio = $importe->dividedBy($cantidad, 4, RoundingMode::HalfUp);
                $lineas[$clave]['precio_unitario'] = (string) $precio;

                // With many units a 4-decimal price misses by cents: one unit goes apart and absorbs them
                if (! $cantidad->multipliedBy($precio)->toScale(2, RoundingMode::HalfUp)->isEqualTo($importe)) {
                    $resto = $cantidad->minus(1);
                    $lineas[$clave]['cantidad'] = (string) $resto;
                    $lineas[$clave.'-ajuste'] = array_merge($lineas[$clave], [
                        'cantidad' => '1',
                        'precio_unitario' => (string) $importe->minus($resto->multipliedBy($precio)->toScale(2, RoundingMode::HalfUp)),
                    ]);
                }
            }
        }

        return $lineas;
    }

    private function anuladoPorNotas(Comprobante $c): bool
    {
        return BigDecimal::of((string) Comprobante::query()
            ->where('comprobante_referencia_id', $c->id)
            ->where('tipo_comprobante', TipoComprobante::NotaCredito)
            ->whereIn('estado', self::ACEPTADOS)
            ->sum('total'))->toScale(2, RoundingMode::HalfUp)->isGreaterThanOrEqualTo($c->total);
    }

    /** A draft converted from an order deducts every advance of that order that can be used. */
    public function sincronizar(Comprobante $comprobante): void
    {
        $pedido = $this->pedidoDe($comprobante);
        if (! $pedido) {
            return;
        }

        $vigentes = $pedido->anticipos()->get()
            ->filter(fn (Comprobante $a) => $this->motivoNoAplicable($comprobante, $a) === null);

        $comprobante->anticiposAplicados()->whereNotIn('anticipo_id', $vigentes->modelKeys())->get()->each->delete();
        $vigentes->each(fn (Comprobante $a) => $this->aplicar($comprobante, $a));
    }

    /**
     * Checked when the document is numbered, inside the issuing transaction.
     *
     * @return array<string, string>
     */
    public function errores(Comprobante $c): array
    {
        if ($c->es_anticipo) {
            return $this->erroresDeAnticipo($c);
        }

        // Every issued advance of the order must be deducted: otherwise the client would pay it twice
        foreach ($this->pedidoDe($c)?->anticipos()->whereNotNull('correlativo')->whereNotIn('estado', self::CAIDOS)->get() ?? [] as $anticipo) {
            if ($this->acreditado($anticipo)->isGreaterThanOrEqualTo($anticipo->total)) {
                continue;
            }
            if (! $c->anticiposAplicados()->where('anticipo_id', $anticipo->id)->exists()) {
                return ['anticipos' => $this->motivoNoAplicable($c, $anticipo) ?? "Falta descontar el anticipo {$anticipo->numero}."];
            }
        }

        // What is left of each kind of IGV, and of the total, cannot go below zero
        $aplicados = $c->anticiposAplicados()->get();
        foreach ($aplicados->groupBy(fn ($a) => $a->tipo_afectacion_igv->value) as $tipo => $filas) {
            $base = $c->items->filter(fn ($i) => $i->tipo_afectacion_igv->value === (string) $tipo)
                ->reduce(fn (BigDecimal $s, $i) => $s->plus($i->valor_venta), BigDecimal::zero());
            $descontado = $filas->reduce(fn (BigDecimal $s, $a) => $s->plus($a->valor), BigDecimal::zero());
            if ($base->isLessThan($descontado)) {
                return ['anticipos' => 'Las líneas del comprobante no cubren los anticipos: deben tener al menos el mismo importe y tipo de IGV que se adelantó.'];
            }
        }
        if ($aplicados->isNotEmpty() && ! BigDecimal::of($c->total)->isPositive()) {
            return ['anticipos' => 'Los anticipos cubren todo el comprobante: debe quedar un importe por cobrar.'];
        }

        foreach ($c->anticiposAplicados()->orderBy('anticipo_id')->get() as $aplicacion) {
            // Locked in id order: two documents cannot take the same advance at once
            $anticipo = Comprobante::query()->lockForUpdate()->find($aplicacion->anticipo_id);
            if ($motivo = $this->motivoNoAplicable($c, $anticipo)) {
                return ['anticipos' => $motivo];
            }
        }

        return [];
    }

    /** @return array<string, string> */
    private function erroresDeAnticipo(Comprobante $c): array
    {
        $pedido = $c->pedido_anticipo_id ? Pedido::query()->lockForUpdate()->find($c->pedido_anticipo_id) : null;

        if (! $pedido || $pedido->empresa_id !== $c->empresa_id || ! $pedido->convertible()) {
            return ['anticipos' => 'El anticipo debe pertenecer a un pedido pendiente y sin facturar.'];
        }
        if ($pedido->cliente_id !== $c->cliente_id || $pedido->moneda !== $c->moneda) {
            return ['anticipos' => "El anticipo debe tener el mismo cliente y moneda que el {$pedido->codigo}."];
        }
        // The deduction takes one line per advance
        if ($c->items->count() !== 1) {
            return ['items' => 'Un anticipo lleva una sola línea: registra otro anticipo para otro importe.'];
        }
        $afectacion = $pedido->items->first()->tipo_afectacion_igv;
        if ($c->items->contains(fn ($i) => $i->producto_id !== null || $i->tipo_afectacion_igv !== $afectacion)) {
            return ['items' => 'Un anticipo no lleva productos y usa el mismo tipo de IGV del pedido.'];
        }
        if (! $this->comprometido($pedido, soloEmitidos: true, excluir: $c->id)->plus($c->total)->isLessThan($pedido->total)) {
            return ['anticipos' => "Los anticipos deben sumar menos que el total del pedido ({$pedido->total})."];
        }

        return [];
    }

    /** SUNAT deducts advances only on the same kind of document: the first one fixes it for the order. */
    public function tipoObligado(Pedido $pedido): ?TipoComprobante
    {
        return $pedido->anticipos()->whereNotIn('estado', self::CAIDOS)->get()
            ->first(fn (Comprobante $a) => $this->acreditado($a)->isLessThan($a->total))?->tipo_comprobante;
    }

    public function exigirTipo(Pedido $pedido, TipoComprobante $tipo): void
    {
        $obligado = $this->tipoObligado($pedido);
        $this->exigir($obligado === null || $obligado === $tipo, 'tipo_comprobante',
            "El {$pedido->codigo} tiene anticipos con {$obligado?->getLabel()}: el resto va con el mismo tipo de comprobante.");
    }

    /** Money invoiced as advance, or a draft of it, that has not been credited back. */
    public function sostienePedido(Pedido $pedido): bool
    {
        return $pedido->anticipos()->whereNotIn('estado', self::CAIDOS)->get()
            ->contains(fn (Comprobante $a) => $this->acreditado($a)->isLessThan($a->total));
    }

    /** Money already invoiced as advances: issued, standing and net of credit notes. */
    public function adelantado(Pedido $pedido): BigDecimal
    {
        return $this->comprometido($pedido, soloEmitidos: true)->toScale(2, RoundingMode::HalfUp);
    }

    /** Advance drafts, which are not money received yet. */
    public function enBorrador(Pedido $pedido): BigDecimal
    {
        return $this->comprometido($pedido, soloEmitidos: false)->minus($this->adelantado($pedido))->toScale(2, RoundingMode::HalfUp);
    }

    /** Advances of the order that still stand, net of their credit notes. */
    private function comprometido(Pedido $pedido, bool $soloEmitidos, ?int $excluir = null): BigDecimal
    {
        return $pedido->anticipos()
            ->whereNotIn('estado', self::CAIDOS)
            ->when($soloEmitidos, fn ($q) => $q->whereNotNull('correlativo'))
            ->when($excluir, fn ($q, $id) => $q->whereKeyNot($id))
            ->get()
            ->reduce(fn (BigDecimal $suma, Comprobante $a) => $suma->plus($a->total)->minus($this->acreditado($a)), BigDecimal::zero());
    }

    private function acreditado(Comprobante $anticipo): BigDecimal
    {
        return BigDecimal::of((string) Comprobante::query()
            ->where('comprobante_referencia_id', $anticipo->id)
            ->where('tipo_comprobante', TipoComprobante::NotaCredito)
            ->whereNotNull('correlativo')
            ->whereNotIn('estado', self::CAIDOS)
            ->sum('total'))->toScale(2, RoundingMode::HalfUp);
    }

    /** The order this document is the final invoice of. */
    private function pedidoDe(Comprobante $c): ?Pedido
    {
        return $c->es_anticipo || $c->tipo_comprobante->esNota() ? null : Pedido::query()->where('comprobante_id', $c->id)->first();
    }

    private function exigir(bool $condicion, string $campo, string $mensaje): void
    {
        if (! $condicion) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }
    }
}
