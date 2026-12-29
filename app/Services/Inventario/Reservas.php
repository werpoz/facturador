<?php

namespace App\Services\Inventario;

use App\Models\Pedido;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;

/**
 * Stock set aside by pending orders. Derived from the orders themselves, so there is no counter
 * that could drift: available = physical stock - reserved.
 */
class Reservas
{
    /** Order lines that currently hold stock. */
    public static function lineas(?int $excluirComprobanteId = null): Builder
    {
        return Pedido::query()->porAtender()
            ->where('pedidos.reserva_stock', true)
            ->when($excluirComprobanteId, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereNull('pedidos.comprobante_id')->orWhere('pedidos.comprobante_id', '!=', $excluirComprobanteId)))
            ->join('pedido_items', 'pedido_items.pedido_id', '=', 'pedidos.id');
    }

    /**
     * @param  array<int, int>  $productoIds
     * @return array<int, BigDecimal> reserved quantity per product (only the ones with reservations)
     */
    public function cantidades(array $productoIds, ?int $excluirComprobanteId = null, bool $bloquear = false): array
    {
        $filas = self::lineas($excluirComprobanteId)
            ->whereIn('pedido_items.producto_id', $productoIds)
            // A locking read sees orders committed after this transaction started
            ->when($bloquear, fn (Builder $q) => $q->sharedLock())
            ->toBase()->get(['pedido_items.producto_id', 'pedido_items.cantidad']);

        $totales = [];
        foreach ($filas as $fila) {
            $id = (int) $fila->producto_id;
            $totales[$id] = ($totales[$id] ?? BigDecimal::zero())->plus((string) $fila->cantidad);
        }

        return $totales;
    }
}
