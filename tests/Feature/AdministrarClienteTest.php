<?php

namespace Tests\Feature;

use App\Enums\AlExceder;
use App\Enums\Permiso;
use App\Filament\Backoffice\Resources\Pages\ListClientesPlataforma;
use App\Filament\Backoffice\Resources\Pages\ViewClientePlataforma;
use App\Filament\Pages\PuntoDeVenta;
use App\Models\Comprobante;
use App\Models\ComunicacionBaja;
use App\Models\Empresa;
use App\Models\User;
use App\Notifications\InvitacionUsuario;
use App\Services\Facturacion\BajaService;
use App\Services\Plataforma\ControlPlan;
use App\Support\Permisos;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** What the platform owner can do with a company after creating it. */
class AdministrarClienteTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::first();
        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail());
        $this->panel('backoffice');
    }

    private function panel(string $id): void
    {
        Filament::setCurrentPanel($id);
        Filament::setTenant($id === 'admin' ? $this->empresa : null);
        Filament::bootCurrentPanel();
        ControlPlan::olvidar();
    }

    private function ficha(): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test(ViewClientePlataforma::class, ['record' => $this->empresa->getRouteKey()]);
    }

    private function vender(): \Livewire\Features\SupportTesting\Testable
    {
        $this->panel('admin');
        $producto = $this->empresa->productos()->where('codigo', 'S001')->firstOrFail();

        return Livewire::test(PuntoDeVenta::class)->call('agregar', $producto->id)->call('cobrar');
    }

    public function test_el_dueno_corrige_los_datos_de_una_empresa(): void
    {
        $this->empresa->update(['pse_password' => 'secreta']);

        $this->ficha()->callAction('editar', ['razon_social' => 'NOMBRE CORREGIDO SAC', 'telefono' => '999888777'])
            ->assertHasNoActionErrors();

        $e = $this->empresa->fresh();
        $this->assertSame(['NOMBRE CORREGIDO SAC', '999888777', 'secreta'], [$e->razon_social, $e->telefono, $e->pse_password]);
    }

    public function test_el_ruc_sigue_bloqueado_al_editar_si_ya_emitio(): void
    {
        $this->vender();
        $this->panel('backoffice');
        $ruc = $this->empresa->ruc;

        $this->ficha()->callAction('editar', ['ruc' => '20100070970']);

        $this->assertSame($ruc, $this->empresa->fresh()->ruc);
    }

    public function test_una_empresa_suspendida_queda_en_solo_lectura_hasta_reactivarla(): void
    {
        $antes = Comprobante::count();

        $this->ficha()->callAction('suspender', ['motivo' => 'Contrato terminado.'])->assertHasNoActionErrors();
        $this->assertStringContainsString('Contrato terminado.', app(ControlPlan::class)->motivoSoloLectura($this->empresa->fresh()));
        Livewire::test(ListClientesPlataforma::class)->assertSee('Suspendida');

        $this->vender();
        $this->assertSame($antes, Comprobante::count());

        $this->panel('backoffice');
        $this->ficha()->callAction('reactivar');
        $this->vender();
        $this->assertSame($antes + 1, Comprobante::count());
    }

    public function test_reenvia_el_acceso_a_un_usuario_de_la_empresa(): void
    {
        Notification::fake();
        $vendedor = User::where('email', 'vendedor@demo.pe')->firstOrFail();

        $this->ficha()->callAction('reenviarAcceso', ['user_id' => $vendedor->id])->assertHasNoActionErrors();

        Notification::assertSentTo($vendedor, InvitacionUsuario::class);
    }

    public function test_no_reenvia_acceso_a_alguien_de_fuera_de_la_empresa(): void
    {
        Notification::fake();
        $ajeno = User::factory()->create();

        $this->ficha()->callAction('reenviarAcceso', ['user_id' => $ajeno->id])->assertHasActionErrors(['user_id']);

        Notification::assertNothingSent();
    }

    public function test_cambia_un_administrador_mal_escrito_por_el_correcto(): void
    {
        Notification::fake();
        $anterior = User::factory()->create(['email' => 'mal@escrito.pe']);
        $this->empresa->users()->attach($anterior, ['rol' => 'admin']);

        $this->ficha()->callAction('agregarAdmin', [
            'email' => 'Bien@Escrito.pe', 'nombre' => 'Dueña', 'quitar_id' => $anterior->id,
        ])->assertHasNoActionErrors();

        $nuevo = User::where('email', 'bien@escrito.pe')->sole();
        $this->assertSame('admin', $this->empresa->users()->whereKey($nuevo->id)->sole()->pivot->rol);
        $this->assertFalse($this->empresa->users()->whereKey($anterior->id)->exists());
        Notification::assertSentTo($nuevo, InvitacionUsuario::class);
    }

    public function test_un_usuario_que_ya_tenia_acceso_pasa_a_administrador(): void
    {
        Notification::fake();

        $this->ficha()->callAction('agregarAdmin', ['email' => 'vendedor@demo.pe', 'nombre' => 'X'])
            ->assertHasNoActionErrors();

        $this->assertSame('admin', $this->empresa->users()->where('email', 'vendedor@demo.pe')->sole()->pivot->rol);
        Notification::assertNothingSent();
    }

    public function test_una_suscripcion_sin_plan_se_muestra_como_a_medida(): void
    {
        $this->empresa->suscripcion()->create([
            'precio' => 50, 'precio_excedente' => 0, 'al_exceder' => AlExceder::Bloquear,
            'inicio' => today(), 'vence' => today()->addMonth(),
        ]);

        Livewire::test(ListClientesPlataforma::class)->assertSee('A medida')->assertDontSee('Sin suscripción');
        $this->ficha()->assertSee('A medida');
    }

    public function test_suspendida_tampoco_puede_anular_ni_emitir_notas_de_credito(): void
    {
        $this->vender();
        $venta = Comprobante::latest('id')->firstOrFail();
        $this->panel('backoffice');
        $this->ficha()->callAction('suspender', ['motivo' => 'Contrato terminado.']);
        $this->panel('admin');

        $this->assertFalse(Permisos::puede(Permiso::EmitirNotas));
        $this->assertFalse(Permisos::soloNotasDeCredito());
        try {
            app(BajaService::class)->solicitar($venta, 'error de datos');
            $this->fail('A suspended company voided a document');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('suspendida', collect($e->errors())->flatten()->implode(' '));
        }
        $this->assertSame(0, ComunicacionBaja::count());
    }
}
