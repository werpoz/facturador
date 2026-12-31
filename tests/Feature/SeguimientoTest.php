<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\TipoComprobante;
use App\Filament\Resources\Comprobantes\Pages\ViewComprobante;
use App\Filament\Resources\Comprobantes\Tables\ComprobantesTable;
use App\Jobs\EnviarComprobanteJob;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Facturacion\EmisionService;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Que quien emite se entere del resultado, y que nada se reintente para siempre en silencio. */
class SeguimientoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private EmisionService $svc;

    private User $vendedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->svc = app(EmisionService::class);
        $this->vendedor = User::where('email', 'vendedor@demo.pe')->firstOrFail();
        $this->conectarGiorDePrueba($this->empresa);
    }

    private function emitirPendiente(): Comprobante
    {
        Queue::fake();
        $c = $this->empresa->comprobantes()->create([
            'cliente_id' => $this->empresa->clientes()->where('numero_documento', '45678912')->value('id'),
            'serie_id' => $this->empresa->series()->where('serie', 'B001')->value('id'),
            'tipo_comprobante' => TipoComprobante::Boleta, 'serie' => 'B001',
            'fecha_emision' => today(), 'estado' => EstadoComprobante::Borrador, 'user_id' => $this->vendedor->id,
        ]);
        $p = $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();
        $c->items()->create([
            'producto_id' => $p->id, 'descripcion' => $p->descripcion, 'unidad_medida' => $p->unidad_medida, 'cantidad' => 1,
            'precio_unitario' => $p->precioConIgv(), 'tipo_afectacion_igv' => $p->tipo_afectacion_igv,
            'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
        ]);
        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail());

        return $this->svc->emitir($c)->refresh();
    }

    public function test_un_rechazo_avisa_a_quien_emitio_y_al_administrador(): void
    {
        $c = $this->emitirPendiente();
        $this->fingirGior($this->giorRechazado('2800 - Dato no permitido.'));

        $this->svc->enviar($c);

        $this->assertSame(EstadoComprobante::Rechazado, $c->refresh()->estado);
        foreach (['vendedor@demo.pe', 'admin@demo.pe'] as $email) {
            $avisos = User::where('email', $email)->first()->notifications;
            $this->assertCount(1, $avisos, $email);
            $this->assertStringContainsString('rechaz', $avisos->first()->data['title']);
        }
    }

    public function test_tras_demasiados_fallos_pide_revision_una_sola_vez_y_deja_de_reintentar(): void
    {
        $c = $this->emitirPendiente();
        $this->fingirGior(Http::response('caído', 503));

        for ($i = 1; $i <= EmisionService::MAX_INTENTOS; $i++) {
            try {
                $this->svc->enviar($c->refresh());
            } catch (RuntimeException) {
            }
        }

        $c->refresh();
        $this->assertTrue($c->requiereRevision());
        $this->assertStringStartsWith('Requiere revisión', $c->sunat_mensaje);
        $this->assertCount(1, $this->vendedor->notifications);

        // Ya no se insiste: ni por la cola ni por el vigilante
        Http::fake();
        Queue::fake();
        $this->svc->enviar($c);
        $this->artisan('facturacion:vigilar')->assertSuccessful();
        Http::assertNothingSent();
        Queue::assertNotPushed(EnviarComprobanteJob::class);
        $this->assertCount(1, $this->vendedor->refresh()->notifications, 'No repite el aviso');
    }

    public function test_reintentar_a_mano_da_otra_tanda_completa_de_intentos(): void
    {
        $c = $this->emitirPendiente();
        $this->fingirGior(Http::response('caído', 503));
        for ($i = 1; $i <= EmisionService::MAX_INTENTOS; $i++) {
            try {
                $this->svc->enviar($c->refresh());
            } catch (RuntimeException) {
            }
        }
        $this->assertTrue($c->refresh()->requiereRevision());

        $this->svc->emitir($c); // lo que hace el botón "Reintentar"

        $c->refresh();
        $this->assertFalse($c->requiereRevision());
        $this->assertNull($c->revision_at);
        $this->assertSame(0, $c->intentos_envio);
        $this->assertSame(EstadoComprobante::Pendiente, $c->estado);
        $this->assertSame('B001-00000001', $c->numero, 'Conserva su número');
    }

    public function test_el_vigilante_sigue_reencolando_los_que_aun_tienen_intentos(): void
    {
        $c = $this->emitirPendiente();
        $c->forceFill(['updated_at' => now()->subHour()])->saveQuietly();
        Queue::fake();

        $this->artisan('facturacion:vigilar')->assertSuccessful();

        Queue::assertPushed(EnviarComprobanteJob::class);
    }

    public function test_el_detalle_ofrece_xml_y_cdr_y_reintentar_no_habla_de_asignar_numero(): void
    {
        $c = $this->emitirPendiente();
        $c->update(['estado' => EstadoComprobante::Error, 'enlace_xml' => '/comprobantes/1/xml', 'enlace_cdr' => '/comprobantes/1/cdr']);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();

        Livewire::test(ViewComprobante::class, ['record' => $c->getRouteKey()])
            ->assertActionVisible('xml')
            ->assertActionVisible('cdr')
            ->assertActionHidden('pdf')
            ->assertActionHasLabel('emitir', 'Reintentar')
            ->assertActionHasColor('emitir', 'warning');

        $texto = (string) ComprobantesTable::accionEmitir()->record($c)->getModalDescription();
        $this->assertStringContainsString('Conserva su número', $texto);
        $this->assertStringNotContainsString('Se asignará el número correlativo', $texto);
    }

    public function test_el_detalle_rotula_la_afectacion_y_no_muestra_igv_en_lineas_gratuitas(): void
    {
        $c = $this->emitirPendiente();
        Comprobante::sinProteccion(fn () => $c->items()->update(['tipo_afectacion_igv' => '11']));
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();

        Livewire::test(ViewComprobante::class, ['record' => $c->getRouteKey()])
            ->assertSee('Afectación')
            ->assertSee('Gratuito (retiro por premio)')
            ->assertSee('No se cobra');
    }
}
