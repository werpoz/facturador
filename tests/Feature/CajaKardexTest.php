<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoVenta;
use App\Enums\MedioPago;
use App\Enums\TipoComprobante;
use App\Enums\TipoMovimientoStock;
use App\Filament\Pages\CajaPagos;
use App\Filament\Pages\Kardex;
use App\Filament\Resources\Comprobantes\Pages\CreateComprobante;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\MovimientoCaja;
use App\Models\User;
use App\Services\Compras\CompraService;
use App\Services\Facturacion\BajaService;
use App\Services\Facturacion\EmisionService;
use App\Services\Inventario\StockService;
use Brick\Math\BigDecimal;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CajaKardexTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 09:00');
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->signIn('admin@demo.pe');
    }

    private function signIn(string $email): User
    {
        $user = User::where('email', $email)->firstOrFail();
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();

        return $user;
    }

    /** S/ 118.00 paid in cash to a supplier by the admin, and a S/ 50.00 Yape sale payment by the seller. */
    private function movements(): void
    {
        $proveedor = $this->empresa->proveedores()->firstOrFail();
        app(CompraService::class)->registrar($this->empresa, [
            'proveedor_id' => $proveedor->id, 'tipo_documento' => '01', 'serie' => 'F001', 'numero' => '1',
            'fecha_emision' => '2026-03-10', 'forma_pago' => 'contado', 'medio_pago' => 'efectivo',
            'items' => [[
                'producto_id' => $this->empresa->productos()->where('codigo', 'P002')->value('id'),
                'cantidad' => '1', 'costo_unitario' => '118', 'tipo_afectacion_igv' => '10',
            ]],
        ]);
        $seller = User::where('email', 'vendedor@demo.pe')->firstOrFail();
        $venta = $this->empresa->ventas()->create([
            'numero' => 1, 'cliente_id' => $this->empresa->clientes()->value('id'), 'fecha' => today(), 'moneda' => 'PEN',
        ]);
        $venta->pagos()->create(['empresa_id' => $this->empresa->id, 'medio' => 'yape', 'monto' => '50', 'user_id' => $seller->id]);
    }

    public function test_the_cash_screen_adds_income_and_expenses_and_each_seller_only_sees_their_own(): void
    {
        $this->movements();

        Livewire::test(CajaPagos::class)
            ->assertCountTableRecords(2)
            ->assertSee('PEN · Ingresos 50.00 · Egresos 118.00 · Saldo -68.00 · En efectivo -118.00');

        $this->signIn('vendedor@demo.pe');
        Livewire::test(CajaPagos::class)
            ->assertCountTableRecords(1)
            ->assertSee('PEN · Ingresos 50.00 · Egresos 0.00 · Saldo 50.00');
        $this->assertSame(2, MovimientoCaja::deEmpresa($this->empresa->id)->count());
        $this->get(CajaPagos::getUrl())->assertOk();
    }

    public function test_the_kardex_shows_opening_and_closing_balance_of_one_product(): void
    {
        $product = $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();
        $this->travelTo('2026-03-12 09:00');
        app(StockService::class)->mover($product->id, BigDecimal::of('10'), TipoMovimientoStock::Ingreso, motivo: 'Reposición');
        app(StockService::class)->mover($product->id, BigDecimal::of('-3'), TipoMovimientoStock::Salida, motivo: 'Merma');

        Livewire::test(Kardex::class)
            ->filterTable('producto_id', $product->id)
            ->filterTable('fecha', ['desde' => '2026-03-11', 'hasta' => '2026-03-12'])
            ->assertCountTableRecords(2)
            ->assertSee('Saldo inicial 40 · Entradas 10 · Salidas 3 · Saldo final 47');
        $this->get(Kardex::getUrl())->assertOk();
    }

    private function cashInvoice(array $attributes = []): Comprobante
    {
        $c = $this->empresa->comprobantes()->create($attributes + [
            'cliente_id' => $this->empresa->clientes()->where('numero_documento', '20100070970')->value('id'),
            'serie_id' => $this->empresa->series()->where('serie', 'F001')->value('id'),
            'tipo_comprobante' => TipoComprobante::Factura, 'serie' => 'F001', 'fecha_emision' => today(),
            'forma_pago' => 'Contado', 'medio_pago' => MedioPago::Yape, 'estado' => EstadoComprobante::Borrador,
        ]);
        $c->items()->create([
            'descripcion' => 'Servicio', 'cantidad' => 1, 'precio_unitario' => '118', 'tipo_afectacion_igv' => '10',
            'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
        ]);

        return $c;
    }

    public function test_issuing_a_cash_document_puts_the_money_in_the_register(): void
    {
        $issued = app(EmisionService::class)->emitir($this->cashInvoice());

        $payment = $issued->venta->pagos()->sole();
        $this->assertSame([MedioPago::Yape, '118.00'], [$payment->medio, (string) $payment->monto]);
        $this->assertSame(auth()->id(), $payment->user_id);
    }

    public function test_the_form_asks_how_a_cash_document_was_paid(): void
    {
        Livewire::test(CreateComprobante::class)
            ->assertSchemaStateSet(['medio_pago' => MedioPago::Efectivo])
            ->assertSchemaComponentVisible('medio_pago')
            ->fillForm(['forma_pago' => 'Credito'])
            ->assertSchemaComponentHidden('medio_pago');
    }

    /** @return list<string> "medium amount" of the money that still counts */
    private function register(): array
    {
        return MovimientoCaja::deEmpresa($this->empresa->id)->whereNull('anulado_at')->orderBy('id')->get()
            ->map(fn (MovimientoCaja $m) => "{$m->medio->value} {$m->monto}")->all();
    }

    private function rejected(array $attributes = []): Comprobante
    {
        $c = app(EmisionService::class)->emitir($this->cashInvoice($attributes));
        $c->update(['estado' => EstadoComprobante::Rechazado]);

        return $c->refresh();
    }

    public function test_a_voided_cash_document_leaves_the_register(): void
    {
        $issued = app(EmisionService::class)->emitir($this->cashInvoice());
        app(EmisionService::class)->enviar($issued);
        $bajas = app(BajaService::class);

        $bajas->procesar($bajas->solicitar($issued->refresh(), 'Error en el RUC', auth()->id()));
        app(EmisionService::class)->emitir($this->cashInvoice());

        $this->assertSame(['yape 118.00'], $this->register());
    }

    public function test_the_corrected_copy_replaces_the_payment_of_the_rejected_document(): void
    {
        $collected = now();
        $original = $this->rejected();
        $this->travelTo('2026-03-12 09:00');

        $copy = app(EmisionService::class)->duplicar($original, auth()->id());
        $copy->update(['medio_pago' => MedioPago::Efectivo]);
        app(EmisionService::class)->emitir($copy);

        $this->assertSame(['efectivo 118.00'], $this->register());
        $this->assertSame($collected->toDateString(), MovimientoCaja::deEmpresa($this->empresa->id)->whereNull('anulado_at')->sole()->fecha->toDateString());
    }

    public function test_a_copy_that_turns_into_credit_keeps_the_debt(): void
    {
        $copy = app(EmisionService::class)->duplicar($this->rejected(), auth()->id());
        $copy->update(['forma_pago' => 'Credito']);
        $copy->cuotas()->create(['monto' => '118', 'fecha' => '2026-04-10']);
        $copy = app(EmisionService::class)->emitir($copy)->refresh();

        $this->assertSame([], $this->register());
        $this->assertSame('118.00', (string) $copy->venta->saldo());
    }

    public function test_the_copy_of_a_point_of_sale_document_keeps_how_it_was_paid(): void
    {
        $original = $this->rejected(['medio_pago' => null]);
        $original->venta->pagos()->create(['empresa_id' => $this->empresa->id, 'medio' => 'plin', 'monto' => '118', 'user_id' => auth()->id()]);

        $copy = app(EmisionService::class)->duplicar($original, auth()->id());

        $this->assertSame(MedioPago::Plin, $copy->medio_pago);
        app(EmisionService::class)->emitir($copy);
        $this->assertSame(['plin 118.00'], $this->register());
    }

    public function test_an_automatic_payment_can_be_voided_once_the_sale_is_annulled(): void
    {
        $sale = app(EmisionService::class)->emitir($this->cashInvoice())->venta;
        Livewire::test(ViewVenta::class, ['record' => $sale->id])->assertActionHidden('anularPago');

        $sale->forceFill(['estado' => EstadoVenta::Anulada])->save();

        Livewire::test(ViewVenta::class, ['record' => $sale->id])
            ->callAction('anularPago', ['pago_id' => $sale->pagos()->sole()->id])
            ->assertHasNoActionErrors();
        $this->assertSame([], $this->register());
    }

    public function test_the_product_link_opens_the_kardex_of_that_product(): void
    {
        $product = $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();

        Livewire::withQueryParams(['filters' => ['producto_id' => ['value' => $product->id]]])
            ->test(Kardex::class)
            ->assertSet('tableFilters.producto_id.value', $product->id)
            ->assertSee($product->descripcion.' · Saldo inicial');
    }
}
