<?php

namespace App\Models;

use App\Enums\MedioPago;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Money that came in (sale payments) or went out (supplier payments), read as one list.
 * There is no table behind it: it is a union, and it is only ever read.
 */
class MovimientoCaja extends Model
{
    public const INGRESO = 'ingreso';

    public const EGRESO = 'egreso';

    protected $table = 'movimientos_caja';

    protected function casts(): array
    {
        return ['medio' => MedioPago::class, 'fecha' => 'date', 'monto' => 'decimal:2', 'anulado_at' => 'datetime'];
    }

    public static function deEmpresa(int $empresaId): Builder
    {
        // Point of sale payments have no date of their own: the day they were recorded is the payment day
        $ingresos = DB::table('pagos')
            ->join('ventas', 'ventas.id', '=', 'pagos.venta_id')
            ->where('pagos.empresa_id', $empresaId)
            ->selectRaw("pagos.id * 2 as id, coalesce(pagos.fecha, date(pagos.created_at)) as fecha, '".self::INGRESO."' as tipo,
                ventas.moneda as moneda, pagos.medio, pagos.monto, pagos.referencia, pagos.user_id,
                pagos.venta_id, null as compra_id, pagos.anulado_at");

        $egresos = DB::table('pagos_compra')
            ->where('empresa_id', $empresaId)
            ->selectRaw("id * 2 + 1 as id, fecha, '".self::EGRESO."' as tipo,
                'PEN' as moneda, medio, monto, referencia, user_id,
                null as venta_id, compra_id, anulado_at");

        return static::query()->fromSub($ingresos->unionAll($egresos), 'movimientos_caja');
    }

    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
