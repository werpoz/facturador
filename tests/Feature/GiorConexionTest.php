<?php

namespace Tests\Feature;

use App\Filament\Pages\Tenancy\EditarEmpresa;
use App\Models\Bitacora;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Facturacion\Gior\GiorCliente;
use App\Services\Facturacion\Gior\GiorException;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Conexión con Gior: cada empresa usa su propio usuario y contraseña, y con ellos se pide un token de 2 minutos. */
class GiorConexionTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->empresa->update(['pse_proveedor' => 'gior', 'pse_usuario' => 'USER20000000001', 'pse_password' => 'clave-secreta']);

        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    private function tokenOk(string $jwt = 'jwt-1'): array
    {
        return ['access_token' => $jwt, 'token_type' => 'JWT', 'expires_in' => '120'];
    }

    public function test_pide_el_token_con_el_usuario_y_clave_de_la_empresa_en_demo(): void
    {
        Http::fake(['demo-api.sendfact.com/api/auth/token' => Http::response($this->tokenOk())]);

        $this->assertSame('jwt-1', app(GiorCliente::class)->token($this->empresa));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://demo-api.sendfact.com/api/auth/token'
            && $r->method() === 'POST'
            && $r['username'] === 'USER20000000001'
            && $r['password'] === 'clave-secreta');
    }

    public function test_en_produccion_usa_la_api_real(): void
    {
        $this->empresa->update(['pse_entorno' => 'produccion']);
        Http::fake(['api.sendfact.com/api/auth/token' => Http::response($this->tokenOk())]);

        app(GiorCliente::class)->token($this->empresa);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.sendfact.com/api/auth/token');
    }

    public function test_el_token_se_reutiliza_mientras_vale_y_se_renueva_si_se_olvida(): void
    {
        Http::fakeSequence('*/api/auth/token')->push($this->tokenOk('jwt-1'))->push($this->tokenOk('jwt-2'));
        $cliente = app(GiorCliente::class);

        $this->assertSame('jwt-1', $cliente->token($this->empresa));
        $this->assertSame('jwt-1', $cliente->token($this->empresa)); // no vuelve a pedirlo
        Http::assertSentCount(1);

        $cliente->olvidarToken($this->empresa); // p. ej. Gior respondió 401
        $this->assertSame('jwt-2', $cliente->token($this->empresa));
    }

    public function test_si_cambian_las_credenciales_pide_un_token_nuevo(): void
    {
        Http::fakeSequence('*/api/auth/token')->push($this->tokenOk('jwt-1'))->push($this->tokenOk('jwt-2'));
        $cliente = app(GiorCliente::class);
        $cliente->token($this->empresa);

        $this->empresa->update(['pse_password' => 'otra-clave']);

        $this->assertSame('jwt-2', $cliente->token($this->empresa->fresh()));
    }

    public function test_credenciales_invalidas_muestran_el_error_de_gior_y_no_se_guarda_token(): void
    {
        Http::fake(['*/api/auth/token' => Http::response([
            'status' => 401, 'title' => 'Acceso no autorizado.', 'errors' => ['Usuario o contraseña inválidos.'],
        ], 401)]);

        foreach ([1, 2] as $intento) {
            try {
                app(GiorCliente::class)->token($this->empresa);
                $this->fail('Se esperaba GiorException');
            } catch (GiorException $e) {
                $this->assertStringContainsString('Usuario o contraseña inválidos.', $e->getMessage());
            }
        }
        Http::assertSentCount(2); // el error no quedó guardado: se volvió a intentar
    }

    public function test_sin_credenciales_no_llama_a_gior(): void
    {
        Http::fake();
        $this->empresa->update(['pse_usuario' => null]);

        $this->expectException(GiorException::class);
        try {
            app(GiorCliente::class)->token($this->empresa->fresh());
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_la_clave_se_guarda_cifrada_y_no_aparece_en_la_bitacora(): void
    {
        $this->assertNotSame('clave-secreta', DB::table('empresas')->where('id', $this->empresa->id)->value('pse_password'));
        $this->assertSame('clave-secreta', $this->empresa->fresh()->pse_password);
        $this->assertArrayNotHasKey('pse_password', $this->empresa->fresh()->toArray());
        $this->assertStringNotContainsString('clave-secreta', Bitacora::where('modelo_tipo', 'Empresa')->pluck('cambios')->toJson());
    }

    public function test_probar_conexion_correcta(): void
    {
        Http::fake(['*/api/auth/token' => Http::response($this->tokenOk())]);

        Livewire::test(EditarEmpresa::class)
            ->callAction('probarConexion')
            ->assertNotified('Conexión con Gior correcta');
    }

    public function test_probar_conexion_con_clave_incorrecta(): void
    {
        Http::fake(['*/api/auth/token' => Http::response(['status' => 401, 'title' => 'Acceso no autorizado.', 'errors' => ['Usuario o contraseña inválidos.']], 401)]);

        Livewire::test(EditarEmpresa::class)
            ->callAction('probarConexion')
            ->assertNotified('No se pudo conectar con Gior');
    }

    public function test_el_formulario_pide_usuario_y_clave_y_conserva_la_clave_si_se_deja_vacia(): void
    {
        Livewire::test(EditarEmpresa::class)
            ->fillForm(['pse_proveedor' => 'gior', 'pse_usuario' => 'NUEVOUSER', 'pse_password' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $e = $this->empresa->fresh();
        $this->assertSame('NUEVOUSER', $e->pse_usuario);
        $this->assertSame('clave-secreta', $e->pse_password);
    }
}
