<?php

namespace App\Support;

use App\Enums\Permiso;
use App\Models\Empresa;
use App\Services\Plataforma\ControlPlan;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;

/** Punto único para preguntar "¿el usuario actual puede hacer esto en esta empresa?". */
class Permisos
{
    /**
     * Writes that a read-only subscription takes away. Voiding (EmitirNotas) stays because SUNAT
     * sets deadlines, and company settings stay so pending documents can still be sent.
     * A suspension by the platform owner also takes voiding away.
     */
    private const BLOQUEADOS_EN_SOLO_LECTURA = [
        Permiso::EmitirVentas, Permiso::GestionarClientes, Permiso::GestionarProductos,
        Permiso::GestionarSeries, Permiso::GestionarUsuarios, Permiso::GestionarCompras,
    ];

    public static function puede(Permiso $permiso, ?Empresa $empresa = null): bool
    {
        if (! static::puedePorRol($permiso, $empresa)) {
            return false;
        }

        // No user = system process (queue, scheduler): pending work must finish
        if (! auth()->user()) {
            return true;
        }

        $empresa ??= Filament::getTenant();

        if (in_array($permiso, self::BLOQUEADOS_EN_SOLO_LECTURA, true)) {
            return app(ControlPlan::class)->motivoSoloLectura($empresa) === null;
        }

        return $permiso !== Permiso::EmitirNotas || app(ControlPlan::class)->suspension($empresa) === null;
    }

    /** Read-only by subscription, but the user's role still allows voiding with a credit note. */
    public static function soloNotasDeCredito(): bool
    {
        return ! static::puede(Permiso::EmitirVentas)
            && static::puedePorRol(Permiso::EmitirVentas)
            && static::puede(Permiso::EmitirNotas);
    }

    /** The user's role only, ignoring the subscription: for finishing documents already numbered. */
    public static function puedePorRol(Permiso $permiso, ?Empresa $empresa = null): bool
    {
        $user = auth()->user();

        // Sin usuario = proceso del sistema (cola, tarea programada, consola)
        if (! $user) {
            return true;
        }

        $empresa ??= Filament::getTenant();

        return $empresa instanceof Empresa && $user->puede($permiso, $empresa);
    }

    public static function exigir(Permiso $permiso, ?Empresa $empresa = null, string $mensaje = 'No tienes permiso para realizar esta acción.'): void
    {
        if (! static::puede($permiso, $empresa)) {
            $empresa ??= Filament::getTenant();
            $porPlan = $empresa instanceof Empresa && static::puedePorRol($permiso, $empresa)
                ? app(ControlPlan::class)->motivoSoloLectura($empresa) : null;

            throw ValidationException::withMessages(['permiso' => $porPlan ?? $mensaje]);
        }
    }
}
