<?php

namespace App\Filament\Resources\Usuarios\Pages;

use App\Filament\Resources\Usuarios\UsuarioResource;
use App\Models\Membresia;
use App\Models\User;
use App\Services\Plataforma\ControlPlan;
use App\Services\Usuarios\InvitaUsuario;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageUsuarios extends ManageRecords
{
    protected static string $resource = UsuarioResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Agregar usuario')
                ->modalHeading('Agregar usuario a la empresa')
                ->successNotificationTitle('Usuario agregado. Si es nuevo, recibirá un correo para crear su contraseña.')
                ->using(function (array $data): Membresia {
                    $empresa = Filament::getTenant();
                    $email = mb_strtolower(trim($data['email']));
                    $user = User::query()->where('email', $email)->first();

                    if ($user && $empresa->membresias()->where('user_id', $user->id)->exists()) {
                        throw ValidationException::withMessages([
                            'mountedActions.0.data.email' => 'Ese usuario ya tiene acceso a esta empresa.',
                        ]);
                    }

                    // Platform owners do not use up a seat
                    if (! $user?->es_superadmin && ! app(ControlPlan::class)->puedeAgregarUsuario($empresa)) {
                        throw ValidationException::withMessages([
                            'mountedActions.0.data.email' => 'Tu plan no permite más usuarios.',
                        ]);
                    }

                    // All or nothing: a failed invitation email must not leave an account without a company
                    return DB::transaction(function () use ($user, $email, $data, $empresa) {
                        if (! $user) {
                            if (blank($data['nombre'] ?? null)) {
                                throw ValidationException::withMessages([
                                    'mountedActions.0.data.nombre' => 'El usuario es nuevo: escribe su nombre.',
                                ]);
                            }

                            $user = app(InvitaUsuario::class)->crear($email, $data['nombre'], $empresa);
                        }

                        return $empresa->membresias()->create(['user_id' => $user->id, 'rol' => $data['rol']]);
                    });
                }),
        ];
    }
}
