<?php

namespace App\Filament\Pages\Tenancy;

use App\Services\Plataforma\AltaEmpresa;
use Filament\Pages\Tenancy\RegisterTenant;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class RegistrarEmpresa extends RegisterTenant
{
    public static function getLabel(): string
    {
        return 'Registrar empresa';
    }

    /** Solo el dueño del software (superadmin) da de alta empresas, salvo que el registro esté abierto. */
    public static function canView(): bool
    {
        return config('facturacion.registro_abierto') || (bool) auth()->user()?->es_superadmin;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            CamposEmpresa::datos(),
            CamposEmpresa::pse(),
        ]);
    }

    protected function handleRegistration(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $empresa = app(AltaEmpresa::class)->crear($data);
            $empresa->users()->attach(auth()->user(), ['rol' => 'admin']);

            return $empresa;
        });
    }
}
