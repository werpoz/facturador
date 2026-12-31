<?php

namespace Tests\Feature;

use App\Enums\AlExceder;
use App\Enums\EstadoComprobante;
use App\Filament\Backoffice\Resources\Pages\ViewClientePlataforma;
use App\Filament\Pages\PuntoDeVenta;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Suscripcion;
use App\Models\User;
use App\Notifications\AvisoCobro;
use App\Services\Plataforma\ResumenPlataforma;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** Voiding payments, seeing a client's failed documents and billing reminders. */
class CobrosTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 09:00');
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail());
        $this->panel('backoffice');
    }

    private function panel(string $id): void
    {
        Filament::setCurrentPanel($id);
        Filament::setTenant($id === 'admin' ? $this->empresa : null);
        Filament::bootCurrentPanel();
    }

    private function suscribir(string $vence = '2026-03-20'): Suscripcion
    {
        return $this->empresa->suscripcion()->create([
            'precio' => 50, 'precio_excedente' => 0, 'al_exceder' => AlExceder::Bloquear,
            'inicio' => '2026-01-01', 'vence' => $vence,
        ]);
    }

    private function ficha(): Testable
    {
        return Livewire::test(ViewClientePlataforma::class, ['record' => $this->empresa->getRouteKey()]);
    }

    public function test_anular_un_pago_devuelve_el_vencimiento_y_lo_quita_de_lo_cobrado(): void
    {
        $s = $this->suscribir();
        $pago = $s->registrarPago(50, 1);
        $this->assertSame('2026-04-20', $s->fresh()->vence->toDateString());

        $this->ficha()->callAction('anularPago', ['pago_id' => $pago->id, 'motivo' => 'Cargado dos veces'])
            ->assertHasNoActionErrors();

        $this->assertSame('2026-03-20', $s->fresh()->vence->toDateString());
        $this->assertSame('Cargado dos veces', $pago->fresh()->anulado_motivo);
        $this->assertSame(0.0, app(ResumenPlataforma::class)->totales()['cobrado_mes']);
        $this->ficha()->assertSee('Anulado');
    }

    public function test_los_pagos_con_meses_se_anulan_del_ultimo_hacia_atras(): void
    {
        $s = $this->suscribir();
        $primero = $s->registrarPago(50, 1);
        $segundo = $s->registrarPago(50, 1);

        $this->ficha()->callAction('anularPago', ['pago_id' => $primero->id, 'motivo' => 'Error'])
            ->assertHasActionErrors(['pago_id']);
        $this->assertSame('2026-05-20', $s->fresh()->vence->toDateString());

        $this->ficha()->callAction('anularPago', ['pago_id' => $segundo->id, 'motivo' => 'Error']);
        $this->ficha()->callAction('anularPago', ['pago_id' => $primero->id, 'motivo' => 'Error']);
        $this->assertSame('2026-03-20', $s->fresh()->vence->toDateString());
    }

    public function test_anular_un_cobro_de_excedente_no_mueve_el_vencimiento(): void
    {
        $s = $this->suscribir();
        $pago = $s->registrarPago(12, 0);

        $this->ficha()->callAction('anularPago', ['pago_id' => $pago->id, 'motivo' => 'Error']);

        $this->assertSame('2026-03-20', $s->fresh()->vence->toDateString());
        $this->assertNotNull($pago->fresh()->anulado_at);
    }

    public function test_la_ficha_muestra_los_documentos_que_no_llegaron_a_sunat(): void
    {
        $this->panel('admin');
        $producto = $this->empresa->productos()->where('codigo', 'S001')->firstOrFail();
        Livewire::test(PuntoDeVenta::class)->call('agregar', $producto->id)->call('cobrar');
        $c = Comprobante::latest('id')->firstOrFail();
        $c->forceFill(['estado' => EstadoComprobante::Rechazado, 'sunat_mensaje' => 'RUC del receptor no existe'])->save();
        $this->panel('backoffice');

        $this->ficha()->assertSee($c->numero)->assertSee('RUC del receptor no existe');
    }

    public function test_avisa_por_correo_una_vez_en_cada_etapa_del_vencimiento(): void
    {
        Notification::fake();
        $admin = User::where('email', 'admin@demo.pe')->firstOrFail();
        $admin->forceFill(['es_superadmin' => false])->save();
        $vendedor = User::where('email', 'vendedor@demo.pe')->firstOrFail();
        $this->suscribir('2026-03-20');
        $enviados = fn () => Notification::sent($admin, AvisoCobro::class)->count();

        $this->artisan('facturacion:avisar-cobros'); // 10 days before: nothing
        $this->assertSame(0, $enviados());

        foreach (['2026-03-15' => 1, '2026-03-16' => 1, '2026-03-20' => 2, '2026-03-21' => 3, '2026-03-25' => 3] as $dia => $total) {
            $this->travelTo("{$dia} 08:00");
            $this->artisan('facturacion:avisar-cobros');
            $this->artisan('facturacion:avisar-cobros');
            $this->assertSame($total, $enviados(), $dia);
        }

        Notification::assertNotSentTo($vendedor, AvisoCobro::class);
    }

    public function test_no_avisa_a_una_empresa_suspendida(): void
    {
        Notification::fake();
        User::where('email', 'admin@demo.pe')->update(['es_superadmin' => false]);
        $this->suscribir('2026-03-10');
        $this->empresa->forceFill(['suspendida_motivo' => 'Baja'])->save();

        $this->artisan('facturacion:avisar-cobros');

        Notification::assertNothingSent();
    }
}
