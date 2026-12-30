<?php

namespace App\Services\Ventas;

use App\Enums\EstadoComprobante;
use App\Enums\MedioPago;
use App\Enums\Moneda;
use App\Enums\TipoComprobante;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Serie;
use App\Services\Facturacion\EmisionService;
use Illuminate\Validation\ValidationException;

/** Turns the lines of a quote or order into a draft invoice or receipt. */
class BorradorComprobante
{
    public function __construct(private EmisionService $emision) {}

    public function serie(Empresa $empresa, TipoComprobante $tipo, int $serieId): Serie
    {
        $this->exigir(in_array($tipo, [TipoComprobante::Factura, TipoComprobante::Boleta], true), 'tipo_comprobante', 'Solo se convierte a boleta o factura.');
        $this->exigir($tipo !== TipoComprobante::Factura || $empresa->permiteFacturas(), 'tipo_comprobante', 'Tu régimen no permite emitir facturas.');

        $serie = $empresa->series()->where('tipo_comprobante', $tipo)->where('activo', true)->find($serieId);
        $this->exigir($serie !== null, 'serie_id', 'Elige una serie activa.');

        return $serie;
    }

    /** Must run inside the transaction that links the draft to its origin. */
    public function crear(Empresa $empresa, int $clienteId, Moneda $moneda, Serie $serie, iterable $items): Comprobante
    {
        $comprobante = $empresa->comprobantes()->create([
            'cliente_id' => $clienteId,
            'serie_id' => $serie->id,
            'tipo_comprobante' => $serie->tipo_comprobante,
            'serie' => $serie->serie,
            'fecha_emision' => today(),
            'moneda' => $moneda,
            'forma_pago' => 'Contado',
            'medio_pago' => MedioPago::Efectivo,
            'estado' => EstadoComprobante::Borrador,
            'user_id' => auth()->id(),
        ]);

        foreach ($items as $item) {
            $comprobante->items()->create(collect($item->getAttributes())->except(['id', 'cotizacion_id', 'pedido_id'])->all());
        }

        return $this->emision->recalcular($comprobante);
    }

    private function exigir(bool $condicion, string $campo, string $mensaje): void
    {
        if (! $condicion) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }
    }
}
