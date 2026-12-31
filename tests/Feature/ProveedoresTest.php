<?php

namespace Tests\Feature;

use App\Filament\Resources\Proveedores\Pages\ManageProveedores;
use App\Filament\Resources\Proveedores\ProveedorResource;
use App\Models\Bitacora;
use App\Models\Empresa;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Proveedores: a quién le compramos. Únicos por empresa y solo los gestiona el administrador. */
class ProveedoresTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->entrarComo('admin@demo.pe');
    }

    private function entrarComo(string $email): void
    {
        $this->actingAs(User::where('email', $email)->firstOrFail());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    public function test_admin_registra_un_proveedor(): void
    {
        Livewire::test(ManageProveedores::class)
            ->callAction('create', [
                'tipo_documento' => '6',
                'numero_documento' => '20999888777',
                'razon_social' => 'DISTRIBUIDORA NORTE SAC',
                'telefono' => '987654321',
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('proveedores', [
            'empresa_id' => $this->empresa->id,
            'numero_documento' => '20999888777',
            'razon_social' => 'DISTRIBUIDORA NORTE SAC',
        ]);
        $this->assertTrue(Bitacora::where('descripcion', 'like', '%20999888777%')->exists());
    }

    public function test_la_empresa_demo_trae_proveedores(): void
    {
        $this->assertTrue($this->empresa->proveedores()->where('numero_documento', '20100130204')->exists());
        $this->seed(DatabaseSeeder::class); // se puede correr de nuevo sin duplicar
        $this->assertSame(2, $this->empresa->proveedores()->count());
    }

    public function test_no_se_repite_el_documento_en_la_misma_empresa(): void
    {
        $this->empresa->proveedores()->create([
            'tipo_documento' => '6', 'numero_documento' => '20999888777', 'razon_social' => 'PRIMERO SAC',
        ]);

        Livewire::test(ManageProveedores::class)
            ->callAction('create', [
                'tipo_documento' => '6',
                'numero_documento' => '20999888777',
                'razon_social' => 'DUPLICADO SAC',
            ])
            ->assertHasActionErrors(['numero_documento' => 'unique']);

        $this->assertSame(1, $this->empresa->proveedores()->where('numero_documento', '20999888777')->count());
    }

    public function test_el_ruc_debe_tener_11_digitos(): void
    {
        Livewire::test(ManageProveedores::class)
            ->callAction('create', [
                'tipo_documento' => '6',
                'numero_documento' => '2099',
                'razon_social' => 'CORTO SAC',
            ])
            ->assertHasActionErrors(['numero_documento']);
    }

    public function test_contador_consulta_pero_no_modifica(): void
    {
        $this->entrarComo('contador@demo.pe');

        $this->get('/admin/'.$this->empresa->ruc.'/proveedores')->assertOk();
        $this->assertFalse(ProveedorResource::canCreate());
    }

    public function test_vendedor_no_entra_a_proveedores(): void
    {
        $this->entrarComo('vendedor@demo.pe');

        $this->get('/admin/'.$this->empresa->ruc.'/proveedores')->assertForbidden();
    }
}
