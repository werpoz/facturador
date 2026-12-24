<?php

namespace App\Services\Usuarios;

use App\Models\Empresa;
use App\Models\User;
use App\Notifications\InvitacionUsuario;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class InvitaUsuario
{
    /**
     * La cuenta nace con una contraseña aleatoria que nadie conoce. El dueño del correo crea la suya
     * desde el enlace que recibe: así un administrador no puede "preparar" una cuenta ajena con una
     * clave que él sepa y esperar a que otra empresa la agregue.
     */
    public function crear(string $email, string $nombre, Empresa $empresa): User
    {
        $user = User::create(['name' => $nombre, 'email' => $email, 'password' => Str::password(40)]);

        $this->enviarAcceso($user, $empresa);

        return $user;
    }

    /** Sends the link to set a password; only the owner of the mailbox receives it. */
    public function enviarAcceso(User $user, Empresa $empresa): void
    {
        // The link always points to the client panel, whoever sends the invitation
        $panel = Filament::getPanel('admin');
        $token = Password::broker($panel->getAuthPasswordBroker())->createToken($user);
        $user->notify(new InvitacionUsuario($panel->getResetPasswordUrl($token, $user), $empresa->getFilamentName()));
    }
}
