<?php

namespace Tests\Feature;

use App\Enums\AlExceder;
use App\Filament\Backoffice\Resources\ClientePlataformaResource;
use App\Filament\Backoffice\Resources\Pages\ListClientesPlataforma;
use App\Filament\Backoffice\Resources\PlanResource;
use App\Filament\Resources\Usuarios\Pages\ManageUsuarios;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\User;
use App\Notifications\InvitacionUsuario;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class PlataformaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->como('admin@demo.pe');
    }

    private function como(string $email): void
    {
        $this->actingAs(User::where('email', $email)->firstOrFail());
        Filament::setCurrentPanel('backoffice');
        Filament::setTenant(null);
        Filament::bootCurrentPanel();
    }

    private function otraEmpresa(): Empresa
    {
        return Empresa::create(['ruc' => '20100070970', 'razon_social' => 'OTRA SAC', 'regimen_tributario' => 'mype', 'direccion' => 'Av. 1']);
    }

    private function suscripcion(Empresa $empresa, array $datos = []): Suscripcion
    {
        return Suscripcion::create($datos + [
            'empresa_id' => $empresa->id, 'al_exceder' => AlExceder::Bloquear, 'precio' => 30,
            'inicio' => today(), 'vence' => today()->addMonth(),
        ]);
    }

    public function test_solo_el_superadmin_entra_al_panel_de_plataforma(): void
    {
        Livewire::test(ListClientesPlataforma::class)->assertOk();
        $this->assertTrue(PlanResource::canViewAny());

        $this->como('vendedor@demo.pe');

        Livewire::test(ListClientesPlataforma::class)->assertForbidden();
        $this->assertFalse(PlanResource::canViewAny());
        $this->assertFalse(ClientePlataformaResource::canViewAny());
    }

    public function test_configura_la_suscripcion_de_otra_empresa_y_registra_un_pago(): void
    {
        $otra = $this->otraEmpresa();

        Livewire::test(ListClientesPlataforma::class)
            ->assertCanSeeTableRecords([$this->empresa, $otra])
            ->callAction(TestAction::make('suscripcion')->table($otra), [
                'limite_documentos' => 250, 'precio' => 45, 'precio_excedente' => 0.2, 'al_exceder' => 'cobrar',
            ])
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('pago')->table($otra), ['monto' => 90, 'meses' => 2])
            ->assertHasNoFormErrors();

        $s = $otra->suscripcion()->firstOrFail();
        $this->assertSame(250, $s->limite_documentos);
        $this->assertSame(AlExceder::Cobrar, $s->al_exceder);
        $this->assertSame(today()->addMonthNoOverflow()->addMonthsNoOverflow(2)->toDateString(), $s->vence->toDateString());
        $this->assertSame('90.00', $s->pagos()->sole()->monto);
    }

    public function test_el_consumo_de_otra_empresa_no_queda_oculto_por_la_empresa_actual(): void
    {
        $otra = $this->otraEmpresa();
        $this->suscripcion($otra, ['limite_documentos' => 10]);
        // Written without model events: inside the panel Filament would reassign them to the current company
        $serie = DB::table('series')->insertGetId(['empresa_id' => $otra->id, 'tipo_comprobante' => '03', 'serie' => 'B001']);
        $cliente = DB::table('clientes')->insertGetId(['empresa_id' => $otra->id, 'tipo_documento' => '1', 'numero_documento' => '12345678', 'razon_social' => 'X']);
        DB::table('comprobantes')->insert([
            'empresa_id' => $otra->id, 'cliente_id' => $cliente, 'serie_id' => $serie, 'tipo_comprobante' => '03',
            'serie' => 'B001', 'correlativo' => 1, 'fecha_emision' => today(), 'moneda' => 'PEN', 'forma_pago' => 'Contado',
            'estado' => 'aceptado', 'emitido_at' => now(),
        ]);

        Livewire::test(ListClientesPlataforma::class)->assertSee('1 / 10');
    }

    public function test_un_pago_de_una_vencida_cuenta_desde_hoy_y_la_reactiva(): void
    {
        $s = $this->suscripcion($this->empresa, ['inicio' => today()->subMonths(3), 'vence' => today()->subMonth()]);

        $s->registrarPago(30, 1);

        $this->assertSame(today()->addMonthNoOverflow()->toDateString(), $s->fresh()->vence->toDateString());
    }

    public function test_el_plan_limita_los_usuarios(): void
    {
        // The demo company already has two users besides the platform owner
        $this->suscripcion($this->empresa, ['limite_usuarios' => 2]);

        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();

        Livewire::test(ManageUsuarios::class)
            ->callAction('create', ['email' => 'nuevo@demo.pe', 'nombre' => 'Nuevo', 'rol' => 'vendedor'])
            ->assertHasFormErrors(['email']);

        $this->assertNull(User::where('email', 'nuevo@demo.pe')->first());
    }

    public function test_el_historial_de_otra_empresa_no_se_filtra_a_la_actual(): void
    {
        $otra = $this->otraEmpresa();

        Livewire::test(ListClientesPlataforma::class)
            ->callAction(TestAction::make('suscripcion')->table($otra), ['precio' => 45]);

        $log = DB::table('bitacora')->where('modelo_tipo', 'Suscripcion')->sole();
        $this->assertSame($otra->id, (int) $log->empresa_id);
    }

    public function test_se_puede_guardar_con_un_plan_desactivado(): void
    {
        $plan = Plan::create(['nombre' => 'Viejo', 'activo' => false]);
        $this->suscripcion($this->empresa, ['plan_id' => $plan->id]);

        Livewire::test(ListClientesPlataforma::class)
            ->callAction(TestAction::make('suscripcion')->table($this->empresa), ['precio' => 45])
            ->assertHasNoFormErrors();
    }

    public function test_el_backoffice_es_una_direccion_aparte_solo_para_el_superadmin(): void
    {
        $this->get('/backoffice/empresas')->assertOk()->assertSee('Empresas y pagos');
        $this->get('/backoffice/planes')->assertOk();
        $this->get("/admin/{$this->empresa->ruc}/plataforma/empresas")->assertNotFound();

        $this->actingAs(User::where('email', 'vendedor@demo.pe')->firstOrFail());
        $this->get('/backoffice/empresas')->assertForbidden();
    }

    public function test_crea_una_empresa_con_su_administrador_en_un_paso(): void
    {
        Notification::fake();

        Livewire::test(ListClientesPlataforma::class)
            ->callAction('nuevaEmpresa', [
                'ruc' => '20100070970', 'razon_social' => 'CLIENTE NUEVO SAC', 'regimen_tributario' => 'mype',
                'pse_proveedor' => 'fake', 'pse_entorno' => 'beta',
                'admin_email' => 'Dueno@cliente.pe', 'admin_nombre' => 'Dueño',
            ])
            ->assertHasNoFormErrors();

        $empresa = Empresa::where('ruc', '20100070970')->sole();
        $usuario = User::where('email', 'dueno@cliente.pe')->sole();
        $this->assertSame([$usuario->id], $empresa->users()->pluck('users.id')->all(), 'El superadmin no ocupa un cupo');
        $this->assertSame(7, DB::table('series')->where('empresa_id', $empresa->id)->count());
        $this->assertSame(1, DB::table('clientes')->where('empresa_id', $empresa->id)->count());
        Notification::assertSentTo($usuario, InvitacionUsuario::class);
    }
}
