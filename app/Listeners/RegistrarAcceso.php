<?php

namespace App\Listeners;

use App\Models\Bitacora;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;

/**
 * Sign-ins and failed attempts, one entry per company of the account so its administrators can see them.
 * Typed passwords and unknown e-mail addresses are never stored.
 */
class RegistrarAcceso
{
    public function handleLogin(Login $event): void
    {
        $this->registrar('ingresó', 'Ingresó al sistema', $event->user);
    }

    public function handleFailed(Failed $event): void
    {
        $this->registrar('ingreso fallido', 'Intento de ingreso fallido', $event->user);
    }

    private function registrar(string $accion, string $descripcion, mixed $usuario): void
    {
        $usuario = $usuario instanceof User ? $usuario : null;
        $empresas = $usuario?->empresas()->pluck('empresas.id')->all() ?: [null];

        foreach ($empresas as $empresaId) {
            Bitacora::registrar($accion, $usuario ? $descripcion : "{$descripcion} (cuenta no registrada)", empresaId: $empresaId, usuario: $usuario);
        }
    }
}
