<?php

namespace App\Filament\Pages\Tenancy;

use App\Services\Plataforma\AltaEmpresa;
use Filament\Pages\Tenancy\RegisterTenant;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class RegistrarEmpresa extends RegisterTenant
{
    public static function getLabel(): string
    {
        return 'Registrar empresa';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Tres pasos y ya puedes emitir. Lo demás lo completas después en "Datos de la empresa".';
    }

    public function getMaxContentWidth(): Width
    {
        return Width::ThreeExtraLarge;
    }

    /** Solo el dueño del software (superadmin) da de alta empresas, salvo que el registro esté abierto. */
    public static function canView(): bool
    {
        return config('facturacion.registro_abierto') || (bool) auth()->user()?->es_superadmin;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Wizard::make([
                Step::make('Tu empresa')
                    ->icon(Heroicon::OutlinedBuildingOffice2)
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema($this->enDosColumnas(CamposEmpresa::identificacion())),
                Step::make('Contacto')
                    ->icon(Heroicon::OutlinedMapPin)
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema($this->enDosColumnas(CamposEmpresa::contacto())),
                Step::make('SUNAT')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->schema([CamposEmpresa::pse()]),
            ])
                ->contained(false)
                ->submitAction(new HtmlString(Blade::render(
                    '<x-filament::button type="submit">Crear empresa</x-filament::button>'
                ))),
        ]);
    }

    /** The wizard has its own buttons. */
    protected function getFormActions(): array
    {
        return [];
    }

    protected function handleRegistration(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $empresa = app(AltaEmpresa::class)->crear($data);
            $empresa->users()->attach(auth()->user(), ['rol' => 'admin']);

            return $empresa;
        });
    }

    /**
     * The fields are laid out for the wide edit page: here each takes one of two columns.
     *
     * @param  array<int, \Filament\Forms\Components\Field>  $campos
     * @return array<int, \Filament\Forms\Components\Field>
     */
    private function enDosColumnas(array $campos): array
    {
        $anchos = ['razon_social', 'direccion'];

        return array_map(
            fn ($campo) => $campo->columnSpan(in_array($campo->getName(), $anchos, true) ? 'full' : ['md' => 1]),
            $campos,
        );
    }
}
