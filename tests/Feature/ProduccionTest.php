<?php

namespace Tests\Feature;

use App\Enums\TipoComprobante;
use App\Filament\Backoffice\Resources\Pages\ListClientesPlataforma;
use App\Filament\Pages\PuntoDeVenta;
use App\Filament\Pages\Tenancy\EditarEmpresa;
use App\Filament\Resources\Usuarios\Pages\ManageUsuarios;
use App\Http\Controllers\ImprimirComprobanteController;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\GuiaRemision;
use App\Models\Plan;
use App\Models\User;
use App\Services\Facturacion\EmisionService;
use App\Services\Facturacion\GuiaService;
use App\Services\Plataforma\ResumenPlataforma;
use App\Services\Ventas\VentaRapidaService;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** Cases from odd/auditoria-saas.md that must hold before selling. */
class ProduccionTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail());
        $this->panel('admin');
    }

    private function panel(string $id): void
    {
        Filament::setCurrentPanel($id);
        Filament::setTenant($id === 'admin' ? $this->empresa : null);
        Filament::bootCurrentPanel();
    }

    private function venderEnPos(): Testable
    {
        $producto = $this->empresa->productos()->where('codigo', 'S001')->firstOrFail();

        return Livewire::test(PuntoDeVenta::class)->call('agregar', $producto->id);
    }

    // A1
    public function test_cambiar_el_correo_exige_confirmarlo_desde_el_correo_nuevo(): void
    {
        $this->assertTrue(Filament::getPanel('admin')->hasEmailChangeVerification());
    }

    public function test_crear_admin_no_promueve_una_cuenta_existente_sin_confirmacion(): void
    {
        $this->artisan('facturador:crear-admin vendedor@demo.pe')
            ->expectsConfirmation('Ya existe una cuenta con vendedor@demo.pe (Vendedor Demo). ¿Hacerla superadministradora?', 'no')
            ->assertFailed();
        $this->assertFalse((bool) User::where('email', 'vendedor@demo.pe')->value('es_superadmin'));

        $this->artisan('facturador:crear-admin vendedor@demo.pe --promover')->assertSuccessful();
        $this->assertTrue((bool) User::where('email', 'vendedor@demo.pe')->value('es_superadmin'));
    }

    // A2
    public function test_lo_emitido_en_modo_demo_se_imprime_como_prueba_aun_despues_de_pasar_a_produccion(): void
    {
        $this->venderEnPos()->call('cobrar');
        $c = Comprobante::latest('id')->firstOrFail();
        $this->assertSame('simulado', $c->pse_entorno);

        // As if it had been issued through Gior in demo mode
        $c->newQuery()->whereKey($c->id)->toBase()->update(['pse_entorno' => 'beta', 'simulado' => false, 'estado' => 'aceptado']);
        $this->empresa->update(['pse_proveedor' => 'gior', 'pse_entorno' => 'produccion']);

        $c = Comprobante::findOrFail($c->id);
        $this->assertStringContainsString('PRUEBA', (string) ImprimirComprobanteController::advertencia($c));
        $this->assertTrue(app(EmisionService::class)->tieneDatosDePrueba($this->empresa));

        app(EmisionService::class)->borrarDatosDePrueba($this->empresa);
        $this->assertNull(Comprobante::find($c->id));
        $this->assertSame(0, (int) $this->empresa->series()->where('serie', $c->serie)->value('correlativo'));
    }

    // A3
    public function test_el_ruc_no_cambia_despues_de_emitir(): void
    {
        $original = $this->empresa->ruc;
        $this->venderEnPos()->call('cobrar');

        Livewire::test(EditarEmpresa::class)->assertFormFieldIsDisabled('ruc');
        $this->expectException(\LogicException::class);
        $this->empresa->update(['ruc' => '20100070970']);
        $this->assertSame($original, $this->empresa->fresh()->ruc);
    }

    // A7
    public function test_los_dos_paneles_permiten_doble_factor(): void
    {
        foreach (['admin', 'backoffice'] as $panel) {
            $this->assertTrue(Filament::getPanel($panel)->hasMultiFactorAuthentication(), $panel);
        }

        $user = User::where('email', 'admin@demo.pe')->firstOrFail();
        $user->saveAppAuthenticationSecret('SECRETO');
        $this->assertNotSame('SECRETO', \DB::table('users')->where('id', $user->id)->value('app_authentication_secret'));
        $this->assertArrayNotHasKey('app_authentication_secret', $user->toArray());
    }

    // B2
    public function test_una_empresa_sin_suscripcion_aparece_para_atender_y_el_alta_puede_asignar_plan(): void
    {
        $this->assertSame('Sin suscripción', app(ResumenPlataforma::class)->porAtender()->sole()['motivo']);

        Notification::fake();
        $this->panel('backoffice');
        $plan = Plan::create(['nombre' => 'Base', 'limite_documentos' => 100, 'precio' => 30]);

        Livewire::test(ListClientesPlataforma::class)->callAction('nuevaEmpresa', [
            'ruc' => '20100070970', 'razon_social' => 'CLIENTE SAC', 'regimen_tributario' => 'mype',
            'pse_proveedor' => 'fake', 'pse_entorno' => 'beta',
            'admin_email' => 'dueno@cliente.pe', 'admin_nombre' => 'Dueño', 'plan_id' => $plan->id,
        ])->assertHasNoFormErrors();

        $s = Empresa::where('ruc', '20100070970')->sole()->suscripcion;
        $this->assertSame([$plan->id, 100], [$s->plan_id, $s->limite_documentos]);
    }

    // B5
    public function test_cobrar_dos_veces_la_misma_venta_emite_un_solo_comprobante(): void
    {
        $antes = Comprobante::count();
        $pos = $this->venderEnPos();
        $reintento = clone $pos; // same snapshot, as when the response gets lost

        $pos->call('cobrar')->call('cobrar');
        $reintento->call('cobrar');
        $this->assertSame($antes + 1, Comprobante::count());

        $pos->call('nuevaVenta');
        $producto = $this->empresa->productos()->where('codigo', 'S001')->firstOrFail();
        $pos->call('agregar', $producto->id)->call('cobrar');
        $this->assertSame($antes + 2, Comprobante::count());
    }

    // B6
    public function test_si_falla_la_invitacion_no_queda_una_cuenta_huerfana(): void
    {
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('smtp caído'));

        try {
            Livewire::test(ManageUsuarios::class)
                ->callAction('create', ['email' => 'nuevo@demo.pe', 'nombre' => 'Nuevo', 'rol' => 'vendedor']);
        } catch (\Throwable) {
            // the mail error may bubble up; what matters is what stays in the database
        }

        $this->assertFalse(User::where('email', 'nuevo@demo.pe')->exists());
    }

    public function test_una_guia_o_factura_de_demo_no_se_envia_al_entorno_de_produccion(): void
    {
        Queue::fake();
        Http::fake();
        $this->conectarGiorDePrueba($this->empresa);
        $c = $this->venderEnPos()->call('cobrar') ? Comprobante::latest('id')->firstOrFail() : null;
        $serie = $this->empresa->series()->firstOrCreate(['tipo_comprobante' => TipoComprobante::Guia, 'serie' => 'T001']);
        DB::table('guias_remision')->insert([
            'empresa_id' => $this->empresa->id, 'serie_id' => $serie->id, 'serie' => $serie->serie, 'correlativo' => 1,
            'fecha_emision' => today(), 'fecha_inicio_traslado' => today(), 'estado' => 'pendiente', 'pse_entorno' => 'beta',
            'motivo' => '01', 'modalidad' => '02', 'peso_bruto' => 1, 'unidad_peso' => 'KGM',
            'destinatario_tipo_documento' => '6', 'destinatario_numero_documento' => '20100070970', 'destinatario_razon_social' => 'X',
            'partida_ubigeo' => '150101', 'partida_direccion' => 'A', 'llegada_ubigeo' => '150101', 'llegada_direccion' => 'B',
        ]);
        $guia = GuiaRemision::firstOrFail();
        $this->empresa->update(['pse_entorno' => 'produccion']);

        app(GuiaService::class)->procesar($guia);
        app(EmisionService::class)->enviar($c);

        Http::assertNothingSent();
        $this->assertNotNull($guia->refresh()->revision_at);
        $this->assertNotNull($c->refresh()->revision_at);
    }

    public function test_un_error_inesperado_al_cobrar_no_deja_bloqueado_el_punto_de_venta(): void
    {
        $antes = Comprobante::count();
        $fallar = true;
        Comprobante::creating(function () use (&$fallar) {
            if ($fallar) {
                throw new \RuntimeException('base caída');
            }
        });

        $pos = $this->venderEnPos()->call('cobrar')->assertNotified('No se pudo registrar la venta');
        $fallar = false;
        $pos->call('cobrar');

        $this->assertSame($antes + 1, Comprobante::count());
    }

    /** Replaces the sale service: $antes runs around the real one to simulate a failure. */
    private function servicioDeVenta(\Closure $antes): void
    {
        $real = app(VentaRapidaService::class);
        $this->app->bind(VentaRapidaService::class, fn () => new class($real, $antes) extends VentaRapidaService
        {
            public function __construct(private VentaRapidaService $real, private \Closure $falla) {}

            public function registrar(mixed ...$args): Comprobante
            {
                return ($this->falla)($this->real, $args);
            }
        });
    }

    public function test_si_falla_una_pestana_no_muestra_la_venta_de_la_otra(): void
    {
        $antes = Comprobante::count();
        $fallida = $this->venderEnPos();
        $this->servicioDeVenta(function (VentaRapidaService $real, array $args) {
            // The same cashier completes a sale in another tab, then this one fails without saving
            $real->registrar(...['claveVenta' => (string) \Str::uuid()] + $args);
            throw new \RuntimeException('base caída');
        });

        $fallida->call('cobrar')
            ->assertNotified('No se pudo registrar la venta')
            ->assertSet('ultimaVentaId', null);
        $this->assertSame($antes + 1, Comprobante::count());
    }

    public function test_un_error_despues_de_guardar_muestra_la_venta_guardada(): void
    {
        $antes = Comprobante::count();
        $pos = $this->venderEnPos();
        $this->servicioDeVenta(function (VentaRapidaService $real, array $args) {
            $real->registrar(...$args);
            throw new \RuntimeException('cola caída');
        });

        $pos->call('cobrar');

        $this->assertSame($antes + 1, Comprobante::count());
        $pos->assertSet('ultimaVentaId', Comprobante::latest('id')->value('id'));
    }

    public function test_la_base_impide_cobrar_dos_veces_aunque_se_pierda_la_cache(): void
    {
        $antes = Comprobante::count();
        $pos = $this->venderEnPos();
        $reintento = clone $pos;

        $pos->call('cobrar');
        Cache::flush();
        $reintento->call('cobrar');

        $this->assertSame($antes + 1, Comprobante::count());
        $reintento->assertSet('ultimaVentaId', Comprobante::latest('id')->value('id'));
    }

    public function test_duplicar_una_venta_de_caja_no_copia_su_clave(): void
    {
        $this->venderEnPos()->call('cobrar');
        $original = Comprobante::latest('id')->firstOrFail();
        $this->assertNotNull($original->clave_venta);

        $copia = app(EmisionService::class)->duplicar($original);

        $this->assertNull($copia->clave_venta);
    }
}
