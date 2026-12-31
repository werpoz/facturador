<?php

namespace Tests\Feature;

use App\Filament\Backoffice\Resources\DetraccionCodigoResource;
use App\Models\DetraccionCodigo;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DetraccionCatalogoTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_platform_owner_edits_the_code_table(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::oldest('id')->first();

        $user->forceFill(['es_superadmin' => false])->save();
        $this->actingAs($user);
        $this->assertFalse(DetraccionCodigoResource::canViewAny());

        $user->forceFill(['es_superadmin' => true])->save();
        $this->assertTrue(DetraccionCodigoResource::canViewAny());
        $this->assertFalse(DetraccionCodigoResource::canDelete(DetraccionCodigo::first()));
    }

    public function test_the_table_starts_with_the_service_codes(): void
    {
        $this->assertSame(['019' => '10.000', '022' => '12.000', '037' => '12.000'],
            DetraccionCodigo::query()->orderBy('codigo')->pluck('porcentaje', 'codigo')->map(fn ($p) => (string) $p)->all());
    }
}
