<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Filament\Pages\PuntoDeVenta;
use App\Filament\Resources\Comprobantes\Pages\ViewComprobante;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\User;
use App\Notifications\EnvioComprobante;
use App\Services\Comprobantes\CompartirComprobante;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** Sending an issued document to the customer by email or WhatsApp. */
class EnvioClienteTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Comprobante $comprobante;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->actingAs(User::where('email', 'vendedor@demo.pe')->firstOrFail());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();

        $producto = $this->empresa->productos()->where('codigo', 'S001')->firstOrFail();
        Livewire::test(PuntoDeVenta::class)->call('agregar', $producto->id)->call('cobrar');
        $this->comprobante = Comprobante::latest('id')->firstOrFail();
    }

    private function compartir(): CompartirComprobante
    {
        return app(CompartirComprobante::class);
    }

    public function test_el_cliente_abre_su_comprobante_sin_cuenta_con_el_enlace(): void
    {
        $enlace = $this->compartir()->enlace($this->comprobante);
        auth()->logout();

        $respuesta = $this->get($enlace)->assertOk()->assertSee($this->comprobante->numero);

        // The format switch keeps working for someone without an account
        preg_match('/href="([^"]*formato=ticket[^"]*)"/', $respuesta->getContent(), $m);
        $this->get(html_entity_decode($m[1]))->assertOk()->assertSee($this->comprobante->numero);
    }

    public function test_el_enlace_no_sirve_para_otro_documento_ni_despues_de_vencer(): void
    {
        $enlace = $this->compartir()->enlace($this->comprobante);
        $id = $this->comprobante->id;
        $otro = $this->comprobante->replicate(['clave_venta', 'correlativo'])->fill(['correlativo' => 999]);
        $otro->save();
        auth()->logout();

        $this->get("/d/{$id}")->assertForbidden();
        $this->get(str_replace("/d/{$id}?", "/d/{$otro->id}?", $enlace))->assertForbidden();

        $this->travel(CompartirComprobante::DIAS + 1)->days();
        $this->get($enlace)->assertForbidden();
    }

    public function test_un_borrador_no_se_comparte(): void
    {
        $this->assertTrue($this->compartir()->disponible($this->comprobante));

        foreach ([EstadoComprobante::Borrador, EstadoComprobante::Rechazado, EstadoComprobante::Anulado] as $estado) {
            $this->comprobante->forceFill(['estado' => $estado])->save();
            $this->assertFalse($this->compartir()->disponible($this->comprobante), $estado->value);
        }

        $borrador = $this->comprobante->replicate(['clave_venta', 'correlativo'])->fill(['estado' => EstadoComprobante::Borrador]);
        $borrador->save();
        $enlace = $this->compartir()->enlace($borrador);
        auth()->logout();
        $this->get($enlace)->assertNotFound();
    }

    public function test_enviar_por_correo_manda_el_enlace_a_la_direccion_indicada(): void
    {
        Notification::fake();

        Livewire::test(ViewComprobante::class, ['record' => $this->comprobante->id])
            ->callAction('enviarCorreo', ['email' => 'cliente@correo.pe'])
            ->assertHasNoActionErrors();

        Notification::assertSentOnDemand(EnvioComprobante::class, function (EnvioComprobante $n, array $canales, object $destino) {
            $correo = $n->toMail($destino);

            return $destino->routes['mail'] === 'cliente@correo.pe' && str_contains($correo->actionUrl, "/d/{$this->comprobante->id}?");
        });
    }

    public function test_whatsapp_usa_el_telefono_del_cliente_con_el_codigo_de_peru(): void
    {
        $this->comprobante->cliente->update(['telefono' => '987 654 321']);
        $url = $this->compartir()->whatsapp($this->comprobante->fresh());

        $this->assertStringStartsWith('https://wa.me/51987654321?text=', $url);
        $this->assertStringContainsString(rawurlencode("/d/{$this->comprobante->id}?"), $url);

        $this->comprobante->cliente->update(['telefono' => null]);
        $this->assertStringStartsWith('https://wa.me/?text=', $this->compartir()->whatsapp($this->comprobante->fresh()));
    }

    public function test_la_venta_registrada_ofrece_enviarla_por_whatsapp(): void
    {
        $producto = $this->empresa->productos()->where('codigo', 'S001')->firstOrFail();

        Livewire::test(PuntoDeVenta::class)->call('agregar', $producto->id)->call('cobrar')->assertSee('https://wa.me/', false);
    }
}
