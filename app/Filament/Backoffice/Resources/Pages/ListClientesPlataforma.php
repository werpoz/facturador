<?php

namespace App\Filament\Backoffice\Resources\Pages;

use App\Enums\AlExceder;
use App\Filament\Backoffice\Resources\ClientePlataformaResource;
use App\Filament\Pages\Tenancy\CamposEmpresa;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\User;
use App\Services\Plataforma\AltaEmpresa;
use App\Services\Usuarios\InvitaUsuario;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;

class ListClientesPlataforma extends ListRecords
{
    protected static string $resource = ClientePlataformaResource::class;

    protected static ?string $title = 'Empresas y pagos';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('nuevaEmpresa')
                ->label('Nueva empresa')
                ->icon('heroicon-o-plus')
                ->visible(fn () => ClientePlataformaResource::esSuperadmin())
                ->modalWidth(Width::FiveExtraLarge)
                ->modalSubmitActionLabel('Crear empresa')
                ->schema([
                    CamposEmpresa::datos(),
                    CamposEmpresa::pse(),
                    Select::make('plan_id')
                        ->label('Plan')
                        ->options(fn () => Plan::query()->where('activo', true)->pluck('nombre', 'id'))
                        ->helperText('Sin plan, la empresa queda sin límites. Vence en un mes; ajústalo en la ficha.'),
                    Section::make('Administrador de la empresa')
                        ->description('Si es una cuenta nueva, recibe un correo para crear su contraseña.')
                        ->columns(2)
                        ->schema([
                            TextInput::make('admin_email')->label('Correo')->email()->required()->maxLength(255),
                            TextInput::make('admin_nombre')->label('Nombre')->required()->maxLength(255),
                        ]),
                ])
                ->action(function (array $data) {
                    $email = mb_strtolower(trim($data['admin_email']));
                    $nombre = $data['admin_nombre'];
                    $plan = Plan::find($data['plan_id'] ?? null);
                    unset($data['admin_email'], $data['admin_nombre'], $data['plan_id']);

                    DB::transaction(function () use ($data, $email, $nombre, $plan) {
                        $empresa = app(AltaEmpresa::class)->crear($data);
                        $user = User::query()->where('email', $email)->first()
                            ?? app(InvitaUsuario::class)->crear($email, $nombre, $empresa);
                        $empresa->users()->attach($user, ['rol' => 'admin']);

                        if ($plan) {
                            $empresa->suscripcion()->create([
                                ...$plan->only(['limite_documentos', 'limite_usuarios', 'precio', 'precio_excedente']),
                                'plan_id' => $plan->id, 'al_exceder' => AlExceder::Bloquear,
                                'inicio' => today(), 'vence' => today()->addMonthNoOverflow(),
                            ]);
                        }
                    });

                    Notification::make()->success()->title('Empresa creada')->send();
                }),
        ];
    }
}
