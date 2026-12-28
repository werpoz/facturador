<?php

namespace App\Services\Cotizaciones;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoCotizacion;
use App\Enums\Moneda;
use App\Enums\Permiso;
use App\Enums\TipoAfectacionIgv;
use App\Enums\TipoComprobante;
use App\Enums\UnidadMedida;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\Empresa;
use App\Services\Facturacion\CalculadoraTotales;
use App\Services\Facturacion\EmisionService;
use App\Support\Permisos;
use App\Support\Secuencia;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CotizacionService
{
    public const DIAS_VALIDEZ = 15;

    public function __construct(
        private CalculadoraTotales $calculadora,
        private EmisionService $emision,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  cliente_id, sucursal_id, valida_hasta, moneda, observaciones
     * @param  array<int, array<string, mixed>>  $items
     * @param  bool  $reemplaza  true marks the origin quote as replaced (new version)
     */
    public function crear(Empresa $empresa, array $datos, array $items, ?Cotizacion $origen = null, bool $reemplaza = false): Cotizacion
    {
        Permisos::exigir(Permiso::EmitirVentas, $empresa);

        $this->exigir($origen === null || $origen->empresa_id === $empresa->id, 'items', 'La cotización de origen no existe.');
        $this->exigir($items !== [], 'items', 'Agrega al menos un ítem.');
        $this->exigir($empresa->clientes()->whereKey($datos['cliente_id'] ?? 0)->exists(), 'cliente_id', 'Selecciona un cliente.');

        $sucursalId = $datos['sucursal_id'] ?? null;
        $this->exigir(! $sucursalId || $empresa->sucursales()->whereKey($sucursalId)->exists(), 'sucursal_id', 'La sucursal no existe.');

        $validaHasta = Carbon::parse($datos['valida_hasta'] ?? today()->addDays(self::DIAS_VALIDEZ))->startOfDay();
        $this->exigir($validaHasta->gte(today()), 'valida_hasta', 'La validez no puede ser anterior a hoy.');

        $lineas = $this->lineas($empresa, $items, $origen, $datos['moneda'] ?? 'PEN');

        return DB::transaction(function () use ($empresa, $datos, $lineas, $origen, $reemplaza, $sucursalId, $validaHasta) {
            if ($origen && $reemplaza) {
                $origen = Cotizacion::query()->lockForUpdate()->findOrFail($origen->id);
                $this->exigir(
                    $origen->comprobante_id === null && $origen->estado !== EstadoCotizacion::Reemplazada,
                    'items',
                    "La {$origen->codigo} ya fue convertida o reemplazada: usa «Duplicar».",
                );
                $origen->update(['estado' => EstadoCotizacion::Reemplazada]);
            }

            $cotizacion = Cotizacion::create([
                'empresa_id' => $empresa->id,
                'sucursal_id' => $sucursalId,
                'cliente_id' => $datos['cliente_id'],
                'numero' => Secuencia::siguiente($empresa->id, 'cotizacion'),
                'fecha' => today(),
                'valida_hasta' => $validaHasta,
                'moneda' => $datos['moneda'] ?? 'PEN',
                'estado' => EstadoCotizacion::Pendiente,
                'basada_en_id' => $origen?->id,
                'observaciones' => $datos['observaciones'] ?? null,
                'user_id' => auth()->id(),
            ] + $this->calculadora->calcularTotales($lineas));

            $cotizacion->items()->createMany($lineas);

            return $cotizacion;
        }, attempts: 3);
    }

    /** Turns the quote into a draft invoice or receipt, keeping the quoted prices. */
    public function convertir(Cotizacion $cotizacion, TipoComprobante $tipo, int $serieId): Comprobante
    {
        $empresa = $cotizacion->empresa;
        Permisos::exigir(Permiso::EmitirVentas, $empresa);

        $this->exigir(in_array($tipo, [TipoComprobante::Factura, TipoComprobante::Boleta], true), 'tipo_comprobante', 'Solo se convierte a boleta o factura.');
        $this->exigir($tipo !== TipoComprobante::Factura || $empresa->permiteFacturas(), 'tipo_comprobante', 'Tu régimen no permite emitir facturas.');

        $serie = $empresa->series()->where('tipo_comprobante', $tipo)->where('activo', true)->find($serieId);
        $this->exigir($serie !== null, 'serie_id', 'Elige una serie activa.');

        return DB::transaction(function () use ($empresa, $cotizacion, $tipo, $serie) {
            $cot = Cotizacion::query()->lockForUpdate()->findOrFail($cotizacion->id);
            $this->exigir($cot->convertible(), 'cotizacion', "La {$cot->codigo} ya no se puede convertir.");
            $this->exigir(
                ! $cot->vencida() || Permisos::puede(Permiso::GestionarProductos, $empresa),
                'cotizacion',
                "La {$cot->codigo} está vencida: genera una nueva o pide a un administrador que la convierta.",
            );

            $comprobante = $empresa->comprobantes()->create([
                'cliente_id' => $cot->cliente_id,
                'serie_id' => $serie->id,
                'tipo_comprobante' => $tipo,
                'serie' => $serie->serie,
                'fecha_emision' => today(),
                'moneda' => $cot->moneda,
                'forma_pago' => 'Contado',
                'estado' => EstadoComprobante::Borrador,
                'user_id' => auth()->id(),
            ]);

            foreach ($cot->items as $item) {
                $comprobante->items()->create(collect($item->getAttributes())->except(['id', 'cotizacion_id'])->all());
            }

            $cot->update(['comprobante_id' => $comprobante->id]);

            return $this->emision->recalcular($comprobante);
        });
    }

    public function rechazar(Cotizacion $cotizacion): void
    {
        Permisos::exigir(Permiso::EmitirVentas, $cotizacion->empresa);
        $this->exigir($cotizacion->convertible(), 'cotizacion', 'Solo se rechaza una cotización pendiente.');
        $cotizacion->update(['estado' => EstadoCotizacion::Rechazada]);
    }

    /**
     * Validates each line and computes its amounts on the server. Without permission to manage
     * products, prices come from the catalog or from a still-valid origin quote.
     */
    private function lineas(Empresa $empresa, array $items, ?Cotizacion $origen, Moneda|string $moneda): array
    {
        $precioLibre = Permisos::puede(Permiso::GestionarProductos, $empresa);
        $productos = $empresa->productos()->whereIn('id', array_filter(array_column($items, 'producto_id')))->get()->keyBy('id');

        // An origin price is only worth something in its own currency
        $moneda = $moneda instanceof Moneda ? $moneda : Moneda::from($moneda);
        $origenVigente = $origen !== null && ! $origen->vencida() && $origen->moneda === $moneda;

        return collect(array_values($items))->map(function (array $item, int $orden) use ($precioLibre, $productos, $origen, $origenVigente) {
            $codigo = $item['codigo'] ?? null;
            $productoId = ((int) ($item['producto_id'] ?? 0)) ?: null;
            $producto = $productos->get($productoId);
            $this->exigir(! $productoId || $producto !== null, 'items', 'Uno de los productos no existe.');

            $descripcion = trim((string) ($item['descripcion'] ?? ''));
            $this->exigir($descripcion !== '', 'items', 'Cada ítem necesita una descripción.');

            $unidad = $item['unidad_medida'] ?? UnidadMedida::Unidad;
            $unidad = $unidad instanceof UnidadMedida ? $unidad : UnidadMedida::from($unidad);
            $afectacion = $item['tipo_afectacion_igv'] ?? TipoAfectacionIgv::Gravado;
            $afectacion = $afectacion instanceof TipoAfectacionIgv ? $afectacion : TipoAfectacionIgv::from($afectacion);

            $cantidad = $this->numero($item['cantidad'] ?? 0);
            $precio = $this->numero($item['precio_unitario'] ?? 0);

            $this->exigir(BigDecimal::of($cantidad)->isGreaterThan(0), 'items', "La cantidad de \"{$descripcion}\" debe ser mayor a cero.");
            $this->exigir(
                $unidad->permiteFracciones() || BigDecimal::of($cantidad)->isEqualTo(BigDecimal::of($cantidad)->toScale(0, RoundingMode::Down)),
                'items',
                "\"{$descripcion}\" se vende por {$unidad->getLabel()}: la cantidad debe ser un número entero.",
            );
            $this->exigir(BigDecimal::of($precio)->isGreaterThan(0), 'items', "\"{$descripcion}\" tiene precio cero.");

            $delOrigen = $origenVigente
                && $origen->items->contains(fn ($i) => $i->mismoPrecio($productoId, $descripcion, $unidad, $precio, $afectacion));

            if (! $precioLibre && ! $delOrigen) {
                $this->exigir(
                    $producto !== null && $producto->activo
                        && $producto->unidad_medida === $unidad
                        && $producto->tipo_afectacion_igv === $afectacion
                        && BigDecimal::of($producto->precioConIgv())->isEqualTo($precio),
                    'items',
                    "El precio o la unidad de \"{$descripcion}\" no coincide con el catálogo. Tu usuario no puede modificarlo.",
                );
                // Same rule as invoices: the catalog decides the wording
                [$descripcion, $codigo] = [$producto->descripcion, $producto->codigo];
            }

            return [
                'producto_id' => $productoId,
                'codigo' => $codigo ?? $producto?->codigo,
                'descripcion' => $descripcion,
                'unidad_medida' => $unidad,
                'tipo_afectacion_igv' => $afectacion,
                'cantidad' => $cantidad,
                'orden' => $orden,
            ] + $this->calculadora->calcularItem($cantidad, $precio, $afectacion);
        })->all();
    }

    private function numero(mixed $valor): string
    {
        $v = str_replace(',', '.', trim((string) $valor));

        return is_numeric($v) ? $v : '0';
    }

    private function exigir(bool $condicion, string $campo, string $mensaje): void
    {
        if (! $condicion) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }
    }
}
