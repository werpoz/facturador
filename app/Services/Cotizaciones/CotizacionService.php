<?php

namespace App\Services\Cotizaciones;

use App\Enums\EstadoCotizacion;
use App\Enums\Moneda;
use App\Enums\Permiso;
use App\Enums\TipoComprobante;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\Empresa;
use App\Services\Facturacion\CalculadoraTotales;
use App\Services\Ventas\BorradorComprobante;
use App\Services\Ventas\LineasDocumento;
use App\Support\Permisos;
use App\Support\Secuencia;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CotizacionService
{
    public const DIAS_VALIDEZ = 15;

    public function __construct(
        private CalculadoraTotales $calculadora,
        private LineasDocumento $armador,
        private BorradorComprobante $borrador,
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

        // An origin price is only worth something while it is valid and in its own currency
        $vigente = $origen !== null && ! $origen->vencida() && $origen->moneda === Moneda::from($this->moneda($datos));
        $lineas = $this->armador->armar($empresa, $items, $vigente ? $origen->items : null);

        return DB::transaction(function () use ($empresa, $datos, $lineas, $origen, $reemplaza, $sucursalId, $validaHasta) {
            if ($origen && $reemplaza) {
                $origen = Cotizacion::query()->lockForUpdate()->findOrFail($origen->id);
                $this->exigir(
                    $origen->comprobante_id === null && $origen->estado !== EstadoCotizacion::Reemplazada && ! $origen->pedidoVigente()->exists(),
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

        $serie = $this->borrador->serie($empresa, $tipo, $serieId);

        return DB::transaction(function () use ($empresa, $cotizacion, $serie) {
            $cot = Cotizacion::query()->lockForUpdate()->findOrFail($cotizacion->id);
            $this->exigir($cot->convertible(), 'cotizacion', "La {$cot->codigo} ya no se puede convertir.");
            $this->exigir(
                ! $cot->vencida() || Permisos::puede(Permiso::GestionarProductos, $empresa),
                'cotizacion',
                "La {$cot->codigo} está vencida: genera una nueva o pide a un administrador que la convierta.",
            );

            $comprobante = $this->borrador->crear($empresa, $cot->cliente_id, $cot->moneda, $serie, $cot->items);

            $cot->update(['comprobante_id' => $comprobante->id]);

            return $comprobante;
        });
    }

    public function rechazar(Cotizacion $cotizacion): void
    {
        Permisos::exigir(Permiso::EmitirVentas, $cotizacion->empresa);
        $this->exigir($cotizacion->convertible(), 'cotizacion', 'Solo se rechaza una cotización pendiente.');
        $cotizacion->update(['estado' => EstadoCotizacion::Rechazada]);
    }

    private function moneda(array $datos): string
    {
        $moneda = $datos['moneda'] ?? 'PEN';

        return $moneda instanceof Moneda ? $moneda->value : $moneda;
    }

    private function exigir(bool $condicion, string $campo, string $mensaje): void
    {
        if (! $condicion) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }
    }
}
