<?php

namespace App\Services\Facturacion;

use App\Enums\Moneda;
use App\Enums\TipoComprobante;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\DetraccionCodigo;
use App\Models\Pedido;
use App\Models\Producto;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * SUNAT detractions (SPOT): the client deposits part of an invoice in the issuer's account at Banco de la Nación.
 * Each document is detracted on its own total, so a final invoice (already net of advances) never repeats them.
 */
class DetraccionService
{
    /**
     * Detraction columns for a document whose totals are already set.
     *
     * @param  Collection<int, ComprobanteItem>  $items
     * @return array<string, mixed>
     */
    public function calcular(Comprobante $c, Collection $items): array
    {
        $vacio = [
            'sujeto_detraccion' => false, 'detraccion_codigo' => null, 'detraccion_porcentaje' => null,
            'detraccion_cuenta' => null, 'detraccion_monto' => '0.00', 'detraccion_retenido' => '0.00',
        ];

        // Receipts and notes never carry it
        if ($c->tipo_comprobante !== TipoComprobante::Factura) {
            return $vacio + ['detraccion_omitida_motivo' => null];
        }

        $sujeto = $c->sujeto_detraccion || ($c->detraccion_omitida_motivo === null && $this->sugerida($c, $items));
        if (! $sujeto) {
            return $vacio;
        }

        $codigos = $this->codigos($c, $items);
        $codigo = $c->detraccion_codigo ?: ($codigos->count() === 1 ? $codigos->first() : null);
        $porcentaje = $codigo ? DetraccionCodigo::query()->where('codigo', $codigo)->where('activo', true)->value('porcentaje') : null;

        $monto = BigDecimal::zero()->toScale(2);
        $retenido = BigDecimal::zero()->toScale(2);
        $enSoles = $this->enSoles($c, $c->total);

        if ($porcentaje !== null && $enSoles !== null) {
            $tasa = BigDecimal::of((string) $porcentaje)->dividedBy(100, 5, RoundingMode::HalfUp);
            // The deposit is made in whole soles
            $monto = $enSoles->multipliedBy($tasa)->toScale(0, RoundingMode::HalfUp)->toScale(2);
            $retenido = $c->moneda === Moneda::Soles
                ? $monto
                : BigDecimal::of($c->total)->multipliedBy($tasa)->toScale(2, RoundingMode::HalfUp);
        }

        return [
            'sujeto_detraccion' => true,
            'detraccion_omitida_motivo' => null,
            'detraccion_codigo' => $codigo,
            'detraccion_porcentaje' => $porcentaje === null ? null : (string) $porcentaje,
            'detraccion_cuenta' => $c->empresa->cuenta_detraccion,
            'detraccion_monto' => (string) $monto,
            'detraccion_retenido' => (string) $retenido,
        ];
    }

    /** An invoice with a detractable product whose whole operation goes over the threshold. */
    public function sugerida(Comprobante $c, Collection $items): bool
    {
        return $c->tipo_comprobante === TipoComprobante::Factura
            && $this->codigos($c, $items)->isNotEmpty()
            && $this->superaMinimo($c);
    }

    /**
     * What blocks numbering a document that declares a detraction.
     *
     * @return array<string, string>
     */
    public function errores(Comprobante $c): array
    {
        if ($c->tipo_comprobante !== TipoComprobante::Factura) {
            return [];
        }

        // Without a rate there is no way to know whether a dollar invoice goes over the threshold
        $necesitaCambio = $c->moneda !== Moneda::Soles && ! $c->tipo_cambio
            && ($c->sujeto_detraccion || ($c->detraccion_omitida_motivo === null && $this->codigos($c, $c->items)->isNotEmpty()));
        if ($necesitaCambio) {
            return ['tipo_cambio' => 'Indica el tipo de cambio del día de emisión para calcular la detracción.'];
        }

        if (! $c->sujeto_detraccion) {
            return [];
        }

        $minimo = config('facturacion.detraccion_monto_minimo');

        return match (true) {
            ! $this->superaMinimo($c) => ['sujeto_detraccion' => "La detracción solo aplica a operaciones de más de S/ {$minimo}."],
            $this->codigos($c, $c->items)->count() > 1 => ['sujeto_detraccion' => 'La factura tiene productos con códigos de detracción distintos: emite una factura por código.'],
            $c->detraccion_porcentaje === null => ['detraccion_codigo' => 'Elige un código de detracción vigente.'],
            blank($c->detraccion_cuenta) => ['sujeto_detraccion' => 'Registra la cuenta de detracciones del Banco de la Nación en "Datos de la empresa".'],
            default => [],
        };
    }

    /** The order behind an advance or its final invoice: the operation is the whole order. */
    private function pedido(Comprobante $c): ?Pedido
    {
        $id = $c->pedido_anticipo_id;
        $query = Pedido::query()->where('empresa_id', $c->empresa_id);

        return $id ? $query->find($id) : ($c->exists ? $query->where('comprobante_id', $c->id)->first() : null);
    }

    public function superaMinimo(Comprobante $c): bool
    {
        // With advances the operation is the whole order; otherwise it is the document itself
        $conAnticipos = $c->es_anticipo || BigDecimal::of($c->total_anticipos ?? 0)->isPositive();
        $operacion = ($conAnticipos ? $this->pedido($c)?->total : null)
            ?? (string) BigDecimal::of($c->total ?? 0)->plus($c->total_anticipos ?? 0);
        $enSoles = $this->enSoles($c, $operacion);

        return $enSoles !== null && $enSoles->isGreaterThan(config('facturacion.detraccion_monto_minimo'));
    }

    /** @return Collection<int, string> distinct codes of the products sold */
    public function codigos(Comprobante $c, Collection $items): Collection
    {
        // An advance has no products of its own: it takes them from the order
        $lineas = $c->es_anticipo ? ($this->pedido($c)?->items ?? collect()) : $items;

        return Producto::query()->where('empresa_id', $c->empresa_id)
            ->whereIn('id', $lineas->pluck('producto_id')->filter())
            ->whereNotNull('detraccion_codigo')
            ->pluck('detraccion_codigo')->unique()->values();
    }

    private function enSoles(Comprobante $c, mixed $monto): ?BigDecimal
    {
        if ($c->moneda === Moneda::Soles) {
            return BigDecimal::of($monto ?? 0);
        }

        return $c->tipo_cambio ? BigDecimal::of($monto ?? 0)->multipliedBy($c->tipo_cambio) : null;
    }
}
