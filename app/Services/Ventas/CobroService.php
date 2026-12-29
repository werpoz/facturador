<?php

namespace App\Services\Ventas;

use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Models\Bitacora;
use App\Models\Pago;
use App\Models\Venta;
use App\Support\Permisos;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;

/** Money received for a credit sale after its document was issued. */
class CobroService
{
    /** @param  array<string, mixed>  $datos  fecha, monto, medio and optional referencia */
    public function registrar(Venta $venta, array $datos): Pago
    {
        $this->exigirPermiso(Permiso::EmitirVentas, $venta, 'Tu usuario no tiene permiso para registrar pagos.');

        if (($datos['medio'] ?? null) instanceof MedioPago) {
            $datos['medio'] = $datos['medio']->value;
        }
        Validator::make($datos, [
            'fecha' => ['required', 'date', 'before_or_equal:today'],
            'monto' => ['required', 'numeric', 'gt:0'],
            'medio' => ['required', new Enum(MedioPago::class)],
            'referencia' => ['nullable', 'string', 'max:255'],
        ], ['fecha.before_or_equal' => 'La fecha del pago no puede ser futura.', 'monto.gt' => 'El monto debe ser mayor a cero.'])->validate();

        return DB::transaction(function () use ($venta, $datos) {
            // Locked: two people collecting at once cannot take more than what is owed
            $venta = Venta::query()->lockForUpdate()->findOrFail($venta->id);
            $monto = BigDecimal::of((string) $datos['monto'])->toScale(2, RoundingMode::HalfUp);

            $this->exigir($venta->porCobrar(), 'venta', 'Solo se cobran ventas al crédito con su comprobante emitido y vigente.');
            $this->exigir($monto->isPositive(), 'monto', 'El monto debe ser mayor a cero.');
            $this->exigir($monto->isLessThanOrEqualTo($venta->saldo()), 'monto', "El monto supera el saldo pendiente ({$venta->saldo()}).");
            $this->exigir(substr((string) $datos['fecha'], 0, 10) >= $venta->fecha->toDateString(), 'fecha', 'El pago no puede ser anterior a la venta.');

            $pago = $venta->pagos()->create([
                'empresa_id' => $venta->empresa_id,
                'medio' => $datos['medio'],
                'monto' => (string) $monto,
                'fecha' => $datos['fecha'],
                'referencia' => $datos['referencia'] ?? null,
                'user_id' => auth()->id(),
            ]);
            Bitacora::registrar('registró', "Registró un pago de {$monto} en la venta {$venta->codigo}", $venta);

            return $pago;
        }, attempts: 3);
    }

    public function anular(Pago $pago): void
    {
        $this->exigirPermiso(Permiso::EmitirNotas, $pago->venta, 'Solo un administrador puede anular un pago.');

        DB::transaction(function () use ($pago) {
            $venta = Venta::query()->lockForUpdate()->findOrFail($pago->venta_id);
            $pago = Pago::query()->findOrFail($pago->id);
            $this->exigir($pago->anulado_at === null, 'pago', 'El pago ya está anulado.');

            $pago->update(['anulado_at' => now()]);
            Bitacora::registrar('anuló', "Anuló un pago de {$pago->monto} en la venta {$venta->codigo}", $venta);
        }, attempts: 3);
    }

    private function exigirPermiso(Permiso $permiso, Venta $venta, string $mensaje): void
    {
        $this->exigir(Permisos::puede($permiso, $venta->empresa), 'permiso', $mensaje);
    }

    private function exigir(bool $condicion, string $campo, string $mensaje): void
    {
        if (! $condicion) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }
    }
}
