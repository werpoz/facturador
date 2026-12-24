<?php

namespace App\Filament\Backoffice\Resources;

use App\Filament\Pages\Tenancy\CamposEmpresa;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Plataforma\ControlPlan;
use App\Services\Usuarios\InvitaUsuario;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;

/** What the platform owner can do with a company after creating it. */
class AccionesCliente
{
    public static function editar(): Action
    {
        return Action::make('editar')
            ->label('Editar empresa')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->visible(fn () => ClientePlataformaResource::esSuperadmin())
            ->modalWidth(Width::FiveExtraLarge)
            ->fillForm(fn (Empresa $record) => $record->attributesToArray()) // the PSE password is hidden
            ->schema([CamposEmpresa::datos(), CamposEmpresa::pse()])
            ->action(function (Empresa $record, array $data) {
                $record->update($data);
                Notification::make()->success()->title('Empresa actualizada')->send();
            });
    }

    public static function suspender(): Action
    {
        return Action::make('suspender')
            ->label('Suspender')
            ->icon('heroicon-o-pause-circle')
            ->color('danger')
            ->visible(fn (Empresa $record) => ClientePlataformaResource::esSuperadmin() && $record->suspendida_motivo === null)
            ->modalDescription('La empresa podrá entrar y consultar, pero no registrar ni emitir.')
            ->schema([TextInput::make('motivo')->label('Motivo (lo verá el cliente)')->required()->maxLength(200)])
            ->action(fn (Empresa $record, array $data) => self::marcarSuspension($record, $data['motivo'], 'Empresa suspendida'));
    }

    public static function reactivar(): Action
    {
        return Action::make('reactivar')
            ->label('Reactivar')
            ->icon('heroicon-o-play-circle')
            ->color('success')
            ->visible(fn (Empresa $record) => ClientePlataformaResource::esSuperadmin() && $record->suspendida_motivo !== null)
            ->requiresConfirmation()
            ->action(fn (Empresa $record) => self::marcarSuspension($record, null, 'Empresa reactivada'));
    }

    public static function reenviarAcceso(): Action
    {
        return Action::make('reenviarAcceso')
            ->label('Reenviar acceso')
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->visible(fn () => ClientePlataformaResource::esSuperadmin())
            ->modalDescription('Recibirá un enlace para crear una contraseña nueva. Vence en 60 minutos.')
            ->schema([
                Select::make('user_id')->label('Usuario')->required()
                    ->options(fn (Empresa $record) => self::usuarios($record)),
            ])
            ->action(function (Empresa $record, array $data) {
                app(InvitaUsuario::class)->enviarAcceso($record->users()->findOrFail($data['user_id']), $record);
                Notification::make()->success()->title('Correo enviado')->send();
            });
    }

    public static function agregarAdmin(): Action
    {
        return Action::make('agregarAdmin')
            ->label('Cambiar administrador')
            ->icon('heroicon-o-user-plus')
            ->color('gray')
            ->visible(fn () => ClientePlataformaResource::esSuperadmin())
            ->modalDescription('Si es una cuenta nueva, recibe un correo para crear su contraseña.')
            ->schema([
                TextInput::make('email')->label('Correo')->email()->required()->maxLength(255),
                TextInput::make('nombre')->label('Nombre')->required()->maxLength(255),
                Select::make('quitar_id')->label('Quitar el acceso a')->placeholder('A nadie')
                    ->options(fn (Empresa $record) => self::usuarios($record, 'admin')),
            ])
            ->action(function (Empresa $record, array $data) {
                $email = mb_strtolower(trim($data['email']));

                DB::transaction(function () use ($record, $data, $email) {
                    $user = User::query()->where('email', $email)->first()
                        ?? app(InvitaUsuario::class)->crear($email, $data['nombre'], $record);
                    $record->users()->syncWithoutDetaching([$user->id => ['rol' => 'admin']]);

                    if (filled($data['quitar_id'] ?? null) && (int) $data['quitar_id'] !== $user->id) {
                        $record->users()->detach($data['quitar_id']);
                    }
                });

                Notification::make()->success()->title('Administrador actualizado')->send();
            });
    }

    public static function anularPago(): Action
    {
        return Action::make('anularPago')
            ->label('Anular pago')
            ->icon('heroicon-o-receipt-refund')
            ->color('danger')
            ->visible(fn (Empresa $record) => ClientePlataformaResource::esSuperadmin()
                && $record->suscripcion?->pagosAnulables()->isNotEmpty())
            ->modalDescription('Si el pago extendió el vencimiento, vuelve a la fecha anterior. No se puede deshacer.')
            ->schema([
                Select::make('pago_id')->label('Pago')->required()
                    ->options(fn (Empresa $record) => $record->suscripcion->pagosAnulables()->mapWithKeys(fn ($p) => [
                        $p->id => "{$p->fecha->format('d/m/Y')} · S/ {$p->monto} · {$p->meses} mes(es)",
                    ])->all()),
                TextInput::make('motivo')->label('Motivo')->required()->maxLength(200),
            ])
            ->action(function (Empresa $record, array $data) {
                $record->suscripcion->anularPago((int) $data['pago_id'], $data['motivo']);
                Notification::make()->success()->title('Pago anulado')->send();
            });
    }

    /** The company's own people; platform owners are not managed from here. */
    private static function usuarios(Empresa $empresa, ?string $rol = null): array
    {
        $usuarios = $empresa->users()->where('es_superadmin', false);
        if ($rol) {
            $usuarios->wherePivot('rol', $rol);
        }

        return $usuarios->get()->mapWithKeys(fn (User $u) => [$u->id => "{$u->name} ({$u->email})"])->all();
    }

    private static function marcarSuspension(Empresa $empresa, ?string $motivo, string $aviso): void
    {
        $empresa->forceFill(['suspendida_motivo' => $motivo])->save(); // not fillable: clients cannot set it
        ControlPlan::olvidar();
        Notification::make()->success()->title($aviso)->send();
    }
}
