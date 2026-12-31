<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\TipoComprobante;
use App\Filament\Resources\Ventas\Pages\ListVentas;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Pago;
use App\Models\User;
use App\Models\Venta;
use App\Services\Facturacion\EmisionService;
use App\Services\Ventas\CobroService;
use App\Services\Ventas\VentaService;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Collecting credit sales after they are issued. */
class CobroVentaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 09:00');
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->como(User::oldest('id')->first());
    }

    private function como(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    /** A S/ 100.00 credit sale in three instalments, or a cash sale. */
    private function venta(string $forma = 'Credito', bool $emitir = true): Venta
    {
        $c = $this->empresa->comprobantes()->create([
            'cliente_id' => $this->empresa->clientes()->where('numero_documento', '00000000')->value('id'),
            'serie_id' => $this->empresa->series()->where('serie', 'B001')->value('id'),
            'tipo_comprobante' => TipoComprobante::Boleta, 'serie' => 'B001', 'fecha_emision' => today(),
            'forma_pago' => $forma, 'estado' => EstadoComprobante::Borrador,
        ]);
        $c->items()->create([
            'descripcion' => 'Servicio', 'cantidad' => 1, 'precio_unitario' => '100', 'tipo_afectacion_igv' => '10',
            'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
        ]);
        if ($forma === 'Credito') {
            foreach (['33.33' => '2026-04-10', '33.34' => '2026-06-10'] as $monto => $fecha) {
                $c->cuotas()->create(['monto' => $monto, 'fecha' => $fecha]);
            }
            $c->cuotas()->create(['monto' => '33.33', 'fecha' => '2026-05-10']);
        }
        if ($emitir) {
            app(EmisionService::class)->emitir($c);
        } else {
            app(EmisionService::class)->recalcular($c);
        }

        return $c->refresh()->venta;
    }

    private function cobrar(Venta $venta, string $monto, string $fecha = '2026-03-10'): Pago
    {
        return app(CobroService::class)->registrar($venta, ['fecha' => $fecha, 'monto' => $monto, 'medio' => 'transferencia', 'referencia' => 'OP-1']);
    }

    private function assertRechaza(string $campo, callable $accion): void
    {
        try {
            $accion();
            $this->fail("Expected an error on {$campo}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($campo, $e->errors(), json_encode($e->errors()));
        }
    }

    public function test_payments_cover_the_oldest_instalment_first(): void
    {
        $venta = $this->venta();

        $this->cobrar($venta, '50');
        $venta->refresh();

        $this->assertSame('50.00', (string) $venta->pagado());
        $this->assertSame('50.00', (string) $venta->saldo());
        $this->assertSame(['0.00', '16.66', '33.34'], $venta->cuotas()->pluck('saldo')->all());
    }

    public function test_an_unpaid_instalment_past_its_date_is_overdue(): void
    {
        $venta = $this->venta();
        $this->cobrar($venta, '33.33');

        $this->travelTo('2026-05-11 09:00');

        $this->assertSame([false, true, false], $venta->refresh()->cuotas()->pluck('vencida')->all());
        $this->assertTrue($venta->tieneCuotasVencidas());
    }

    public function test_it_refuses_payments_that_make_no_sense(): void
    {
        $venta = $this->venta();

        $this->assertRechaza('monto', fn () => $this->cobrar($venta, '0'));
        $this->assertRechaza('monto', fn () => $this->cobrar($venta, '100.01'));
        $this->assertRechaza('fecha', fn () => $this->cobrar($venta, '10', '2026-03-11'));
        $this->assertRechaza('fecha', fn () => $this->cobrar($venta, '10', '2026-03-09'));
        $this->assertRechaza('venta', fn () => $this->cobrar($this->venta('Contado'), '10'));
        $this->assertRechaza('venta', fn () => $this->cobrar($this->venta(emitir: false), '10'));
        $this->assertSame(0, Pago::count());
    }

    public function test_a_voided_payment_returns_to_the_balance(): void
    {
        $venta = $this->venta();
        $pago = $this->cobrar($venta, '100');
        $this->assertSame('0.00', (string) $venta->refresh()->saldo());

        app(CobroService::class)->anular($pago);

        $this->assertNotNull($pago->fresh()->anulado_at);
        $this->assertSame('100.00', (string) $venta->refresh()->saldo());
    }

    /** A payment taken while pending must stay voidable if the document is later rejected. */
    public function test_a_collected_payment_can_be_voided_after_the_sale_stops_being_receivable(): void
    {
        $venta = $this->venta();
        $this->cobrar($venta, '10');
        $venta->principal->update(['estado' => EstadoComprobante::Rechazado]);
        app(VentaService::class)->recalcular($venta);

        Livewire::test(ViewVenta::class, ['record' => $venta->getRouteKey()])->assertActionVisible('anularPago');
    }

    public function test_only_an_administrator_voids_a_payment(): void
    {
        $venta = $this->venta();
        $pago = $this->cobrar($venta, '10');
        $this->como(User::where('email', 'vendedor@demo.pe')->firstOrFail());

        $this->assertRechaza('permiso', fn () => app(CobroService::class)->anular($pago));
        Livewire::test(ViewVenta::class, ['record' => $venta->getRouteKey()])->assertActionHidden('anularPago');
    }

    public function test_the_sale_screen_registers_the_payment_without_asking_if_it_was_received(): void
    {
        $venta = $this->venta();

        Livewire::test(ViewVenta::class, ['record' => $venta->getRouteKey()])
            ->assertActionVisible('registrarPago')
            ->callAction('registrarPago', ['fecha' => '2026-03-10', 'monto' => 100, 'medio' => 'yape'])
            ->assertHasNoActionErrors()
            ->assertActionHidden('registrarPago')
            ->assertSee('Yape');

        $this->assertSame('100.00', Pago::sole()->monto);
    }

    public function test_the_list_filters_the_sales_still_to_be_collected(): void
    {
        $pendiente = $this->venta();
        $pagada = $this->venta();
        foreach (['33.33', '33.33', '33.34'] as $monto) {
            $this->cobrar($pagada, $monto);
        }
        $contado = $this->venta('Contado');

        Livewire::test(ListVentas::class)
            ->filterTable('por_cobrar')
            ->assertCanSeeTableRecords([$pendiente])
            ->assertCanNotSeeTableRecords([$pagada, $contado]);
    }

    public function test_the_printed_document_shows_the_payments_and_the_balance(): void
    {
        $venta = $this->venta();
        $this->cobrar($venta, '40');
        app(CobroService::class)->anular($this->cobrar($venta, '7'));

        $this->get(route('comprobantes.imprimir', Comprobante::findOrFail($venta->comprobante_principal_id)))
            ->assertOk()
            ->assertSeeInOrder(['Pagos', 'Transferencia', '40.00', 'Saldo pendiente', '60.00'])
            ->assertDontSee('7.00');
    }
}
