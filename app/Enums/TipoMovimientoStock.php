<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum TipoMovimientoStock: string implements HasColor, HasLabel
{
    case Inicial = 'inicial';
    case Ingreso = 'ingreso';         // llegó mercadería
    case Venta = 'venta';
    case Devolucion = 'devolucion';   // el cliente devolvió (nota de crédito)
    case Ajuste = 'ajuste';           // conteo físico: se corrige al número real
    case Merma = 'merma';             // pérdida, daño, vencimiento, robo
    case Salida = 'salida';           // mercadería que sale sin factura ni boleta
    case Reversion = 'reversion';     // SUNAT rechazó el comprobante: se deshace su movimiento
    case Compra = 'compra';           // mercadería comprada a un proveedor
    case AnulacionCompra = 'anulacion_compra'; // la compra se anuló: se retira lo que había sumado

    public function getLabel(): string
    {
        return match ($this) {
            self::Inicial => 'Stock inicial',
            self::Ingreso => 'Ingreso de mercadería',
            self::Venta => 'Venta',
            self::Devolucion => 'Devolución de cliente',
            self::Ajuste => 'Ajuste por conteo',
            self::Merma => 'Merma o pérdida',
            self::Salida => 'Salida de mercadería',
            self::Reversion => 'Reversión (comprobante rechazado)',
            self::Compra => 'Compra a proveedor',
            self::AnulacionCompra => 'Anulación de compra',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Inicial, self::Ajuste => 'gray',
            self::Ingreso, self::Devolucion, self::Compra => 'success',
            self::Venta, self::Salida => 'primary',
            self::Merma => 'danger',
            self::Reversion, self::AnulacionCompra => 'warning',
        };
    }

    /** Movimientos que una persona puede registrar a mano desde la pantalla de productos */
    public static function manuales(): array
    {
        return [self::Ingreso, self::Salida, self::Ajuste, self::Merma];
    }
}
