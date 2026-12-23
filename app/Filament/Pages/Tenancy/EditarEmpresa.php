<?php

namespace App\Filament\Pages\Tenancy;

use App\Enums\Permiso;
use App\Services\Facturacion\EmisionService;
use App\Services\Facturacion\Gior\GiorCliente;
use App\Services\Facturacion\Gior\GiorException;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

class EditarEmpresa extends EditTenantProfile
{
    public static function getLabel(): string
    {
        return 'Datos de la empresa';
    }

    public static function canView(Model $tenant): bool
    {
        return Permisos::puede(Permiso::GestionarEmpresa, $tenant);
    }

    /** Borrar lo emitido con el simulador antes de empezar a facturar de verdad. */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('probarConexion')
                ->label('Probar conexión con Gior')
                ->icon('heroicon-o-signal')
                ->color('gray')
                ->tooltip('Prueba el usuario y la contraseña guardados: guarda antes si los cambiaste')
                ->visible(fn () => $this->tenant->pse_proveedor === 'gior')
                ->action(function () {
                    $cliente = app(GiorCliente::class);
                    $cliente->olvidarToken($this->tenant); // probar de verdad, no con un token guardado
                    try {
                        $cliente->token($this->tenant);
                        $entorno = $this->tenant->pse_entorno === 'produccion' ? 'producción' : 'demo';
                        Notification::make()->success()->title('Conexión con Gior correcta')
                            ->body("Usuario y contraseña válidos en el entorno {$entorno}.")->send();
                    } catch (GiorException $e) {
                        Notification::make()->danger()->title('No se pudo conectar con Gior')->body($e->getMessage())->send();
                    }
                }),
            Action::make('borrarPruebas')
                ->label('Borrar datos de prueba')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn () => app(EmisionService::class)->tieneDatosDePrueba($this->tenant))
                ->requiresConfirmation()
                ->modalHeading('¿Borrar los comprobantes de prueba?')
                ->modalDescription('Se eliminarán los comprobantes y guías emitidos con el simulador o en modo demo, y la numeración volverá a empezar. Tus clientes, productos y documentos de producción no se tocan. Esta acción no se puede deshacer.')
                ->action(function () {
                    $n = app(EmisionService::class)->borrarDatosDePrueba($this->tenant);
                    Notification::make()->success()->title("Se borraron {$n} documentos de prueba")->send();
                }),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            CamposEmpresa::datos(),
            CamposEmpresa::pse(),
        ]);
    }
}
