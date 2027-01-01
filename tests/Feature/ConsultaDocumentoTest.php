<?php

namespace Tests\Feature;

use App\Filament\Pages\Tenancy\RegistrarEmpresa;
use App\Filament\Resources\Clientes\Pages\ManageClientes;
use App\Filament\Resources\Proveedores\Pages\ManageProveedores;
use App\Models\Empresa;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ConsultaDocumentoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::oldest('id')->first());
        Filament::setCurrentPanel('admin');
        Filament::setTenant(Empresa::oldest('id')->first());
        Filament::bootCurrentPanel();
        config(['services.jsonpe.token' => 'test-token']);
        Http::preventStrayRequests();
    }

    private function search(): TestAction
    {
        return TestAction::make('consultarDocumento')->schemaComponent('numero_documento');
    }

    private function fakeRuc(array $data = []): void
    {
        Http::fake(['api.json.pe/api/ruc' => Http::response(['success' => true, 'data' => $data + [
            'nombre_o_razon_social' => 'AGROLIGHT PERU S.A.C.', 'estado' => 'ACTIVO', 'condicion' => 'HABIDO',
            'direccion' => 'PJ. BASADRE 158', 'direccion_completa' => 'PJ. BASADRE 158, LIMA - LIMA - SANTA ANITA',
            'departamento' => 'LIMA', 'provincia' => 'LIMA', 'distrito' => 'SANTA ANITA', 'ubigeo_sunat' => '150137',
        ]])]);
    }

    public function test_a_dni_fills_the_customer_name(): void
    {
        Http::fake(['api.json.pe/api/dni' => Http::response(['success' => true, 'data' => [
            'nombres' => 'JOSE PEDRO', 'apellido_paterno' => 'CASTILLO', 'apellido_materno' => 'TERRONES', 'direccion_completa' => '',
        ]])]);

        Livewire::test(ManageClientes::class)
            ->mountAction('create')
            ->fillForm(['tipo_documento' => '1', 'numero_documento' => '27427864', 'direccion' => 'Av. Uno 1'])
            ->callAction($this->search())
            ->assertSchemaStateSet(['razon_social' => 'CASTILLO TERRONES JOSE PEDRO', 'direccion' => 'Av. Uno 1']);

        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer test-token') && $r['dni'] === '27427864');
    }

    public function test_a_ruc_fills_the_supplier_and_warns_when_it_is_not_in_good_standing(): void
    {
        $this->fakeRuc(['estado' => 'BAJA DE OFICIO']);

        Livewire::test(ManageProveedores::class)
            ->mountAction('create')
            ->fillForm(['tipo_documento' => '6', 'numero_documento' => '20552103816'])
            ->callAction($this->search())
            ->assertSchemaStateSet(['razon_social' => 'AGROLIGHT PERU S.A.C.', 'direccion' => 'PJ. BASADRE 158, LIMA - LIMA - SANTA ANITA'])
            ->assertNotified('SUNAT lo reporta con estado BAJA DE OFICIO.');
    }

    public function test_a_ruc_fills_the_company_being_registered(): void
    {
        $this->fakeRuc();

        Livewire::test(RegistrarEmpresa::class)
            ->fillForm(['ruc' => '20552103816'])
            ->callAction(TestAction::make('consultarDocumento')->schemaComponent('ruc'))
            ->assertSchemaStateSet(['razon_social' => 'AGROLIGHT PERU S.A.C.', 'ubigeo' => '150137', 'distrito' => 'SANTA ANITA']);
    }

    public function test_a_number_that_is_not_found_leaves_the_form_as_it_was(): void
    {
        Http::fake(['api.json.pe/*' => Http::response(['success' => false], 404)]);

        Livewire::test(ManageClientes::class)
            ->mountAction('create')
            ->fillForm(['tipo_documento' => '1', 'numero_documento' => '00000001', 'razon_social' => 'Escrito a mano'])
            ->callAction($this->search())
            ->assertSchemaStateSet(['razon_social' => 'Escrito a mano'])
            ->assertNotified('No se encontraron datos. Revisa el número; si es correcto, revisa el token de la consulta.');
    }

    public function test_without_a_token_the_button_is_not_shown(): void
    {
        config(['services.jsonpe.token' => null]);

        Livewire::test(ManageClientes::class)
            ->mountAction('create')
            ->assertActionHidden($this->search());
    }

    public function test_a_dni_keeps_its_leading_zero(): void
    {
        Livewire::test(ManageClientes::class)
            ->callAction('create', ['tipo_documento' => '1', 'numero_documento' => '07427864', 'razon_social' => 'CERO'])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('clientes', ['numero_documento' => '07427864']);

        Livewire::test(ManageClientes::class)
            ->callAction('create', ['tipo_documento' => '1', 'numero_documento' => '1234567a', 'razon_social' => 'LETRA'])
            ->assertHasActionErrors(['numero_documento']);
    }
}
