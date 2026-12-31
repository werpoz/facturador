<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\MedioPago;
use App\Enums\TipoComprobante;
use App\Exceptions\ComprobanteInmutable;
use App\Filament\Resources\Comprobantes\Pages\CreateComprobante;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Facturacion\EmisionService;
use App\Services\Facturacion\Gior\GiorDocumento;
use App\Services\Ventas\CobroService;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CuotasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 09:00');
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->actingAs(User::oldest('id')->first());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    /**
     * A S/ 118.00 receipt on credit.
     *
     * @param  array<int, array{0: string, 1: string}>  $cuotas  amount and due date
     */
    private function credito(array $cuotas = [], ?string $vence = null): Comprobante
    {
        $c = $this->empresa->comprobantes()->create([
            'cliente_id' => $this->empresa->clientes()->where('numero_documento', '00000000')->value('id'),
            'serie_id' => $this->empresa->series()->where('serie', 'B001')->value('id'),
            'tipo_comprobante' => TipoComprobante::Boleta, 'serie' => 'B001', 'fecha_emision' => today(),
            'forma_pago' => 'Credito', 'fecha_vencimiento' => $vence, 'estado' => EstadoComprobante::Borrador,
        ]);
        $c->items()->create([
            'descripcion' => 'Servicio', 'cantidad' => 1, 'precio_unitario' => '118', 'tipo_afectacion_igv' => '10',
            'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
        ]);
        foreach ($cuotas as [$monto, $fecha]) {
            $c->cuotas()->create(['monto' => $monto, 'fecha' => $fecha]);
        }

        return $c;
    }

    private function emitir(Comprobante $c): Comprobante
    {
        return app(EmisionService::class)->emitir($c)->refresh();
    }

    private function errorAlEmitir(Comprobante $c): string
    {
        try {
            $this->emitir($c);
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->implode(' ');
        }

        $this->fail('Expected the document to be refused.');
    }

    public function test_every_instalment_is_sent_and_the_last_one_is_the_due_date(): void
    {
        $c = $this->emitir($this->credito([['59', '2026-05-10'], ['59', '2026-04-10']]));

        $this->assertSame('2026-05-10', $c->fecha_vencimiento->toDateString());

        $documento = app(GiorDocumento::class)->construir($c);
        $this->assertSame('2026-05-10', $documento['fecha_vencimiento']);
        $this->assertEquals(118, $documento['forma_pago_credito']['monto_neto_pendiente_pago']);
        $this->assertSame(['2026-04-10', '2026-05-10'], array_column($documento['forma_pago_credito']['cuotas'], 'fecha_pago'));
        $this->assertEquals([59, 59], array_column($documento['forma_pago_credito']['cuotas'], 'monto'));
    }

    public function test_a_credit_sale_needs_at_least_one_instalment(): void
    {
        $this->assertStringContainsString('al menos una cuota', $this->errorAlEmitir($this->credito(vence: '2026-04-10')));
    }

    /** Documents issued before instalments existed only have a due date. */
    public function test_an_issued_document_without_instalments_counts_as_one(): void
    {
        $c = $this->emitir($this->credito([['118', '2026-04-10']]));
        Comprobante::sinProteccion(fn () => $c->cuotas->each->delete());

        $cuotas = app(GiorDocumento::class)->construir($c->fresh())['forma_pago_credito']['cuotas'];

        $this->assertCount(1, $cuotas);
        $this->assertEquals(118, $cuotas[0]['monto']);
        $this->assertSame('2026-04-10', $cuotas[0]['fecha_pago']);
    }

    public function test_instalments_must_add_up_to_the_total_and_fall_after_the_issue_date(): void
    {
        $this->assertStringContainsString('suman', $this->errorAlEmitir($this->credito([['50', '2026-04-10'], ['50', '2026-05-10']])));
        $this->assertStringContainsString('después', $this->errorAlEmitir($this->credito([['59', '2026-03-10'], ['59', '2026-05-10']])));
        $this->assertSame(0, Comprobante::query()->whereNotNull('correlativo')->count());
    }

    public function test_switching_to_cash_drops_the_instalments(): void
    {
        $c = $this->credito([['118', '2026-04-10']]);
        $c->update(['forma_pago' => 'Contado', 'fecha_vencimiento' => null]);

        app(EmisionService::class)->recalcular($c);

        $this->assertSame(0, $c->cuotas()->count());
    }

    public function test_the_instalments_of_an_issued_document_cannot_change(): void
    {
        $c = $this->emitir($this->credito([['118', '2026-04-10']]));

        $this->expectException(ComprobanteInmutable::class);

        $c->cuotas->first()->update(['monto' => '1']);
    }

    public function test_a_corrected_copy_keeps_the_instalments(): void
    {
        $c = $this->emitir($this->credito([['59', '2026-04-10'], ['59', '2026-05-10']]));
        $c->update(['estado' => EstadoComprobante::Rechazado]);

        $copia = app(EmisionService::class)->duplicar($c);

        $this->assertSame(['59.00', '59.00'], $copia->cuotas()->pluck('monto')->all());
    }

    public function test_the_printed_document_shows_the_condition_and_the_instalments(): void
    {
        $c = $this->emitir($this->credito([['59', '2026-04-10'], ['59', '2026-05-10']]));

        $this->get(route('comprobantes.imprimir', $c))
            ->assertOk()
            ->assertSee('Condición de pago:')
            ->assertSee('10/04/2026')
            ->assertSee('10/05/2026');
    }

    public function test_the_form_splits_the_total_and_saves_the_instalments(): void
    {
        $producto = $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();

        Livewire::test(CreateComprobante::class)
            ->fillForm([
                'serie_id' => $this->empresa->series()->where('serie', 'B001')->value('id'),
                'cliente_id' => $this->empresa->clientes()->where('numero_documento', '00000000')->value('id'),
                'forma_pago' => 'Credito',
                'items' => [[
                    'producto_id' => $producto->id, 'descripcion' => 'Servicio', 'unidad_medida' => 'NIU',
                    'cantidad' => '1', 'precio_unitario' => '100', 'tipo_afectacion_igv' => '10',
                ]],
            ])
            ->callAction(TestAction::make('dividirEnCuotas')->schemaComponent('cuotas-seccion'), ['numero' => 3, 'primera' => '2026-04-30'])
            ->call('create')
            ->assertHasNoFormErrors();

        $c = Comprobante::latest('id')->firstOrFail();
        $this->assertSame(['33.33', '33.33', '33.34'], $c->cuotas->pluck('monto')->all());
        $this->assertSame(['2026-04-30', '2026-05-30', '2026-06-30'], $c->cuotas->map(fn ($q) => $q->fecha->toDateString())->all());
        $this->assertSame('2026-06-30', $c->fecha_vencimiento->toDateString());
    }

    public function test_the_sale_shows_its_instalments_as_a_table(): void
    {
        $c = $this->emitir($this->credito([['59', '2026-04-10'], ['59', '2026-05-10']]));
        app(CobroService::class)->registrar($c->venta, ['fecha' => '2026-03-10', 'monto' => '59', 'medio' => MedioPago::Efectivo]);

        Livewire::test(ViewVenta::class, ['record' => $c->venta->id])
            ->assertSeeInOrder(['Cuota', 'Vence', 'Monto', 'Falta', 'Estado'])
            ->assertSeeInOrder(['10/04/2026', 'PEN 59.00', 'PEN 0.00', 'Pagada'])
            ->assertSeeInOrder(['10/05/2026', 'PEN 59.00', 'PEN 59.00', 'Pendiente']);
    }

    public function test_registering_a_payment_proposes_what_is_left_of_the_next_instalment(): void
    {
        $c = $this->emitir($this->credito([['59', '2026-04-10'], ['59', '2026-05-10']]));
        $page = fn () => Livewire::test(ViewVenta::class, ['record' => $c->venta->id])->mountAction('registrarPago');

        $page()->assertSchemaStateSet(['monto' => '59.00']);

        app(CobroService::class)->registrar($c->venta, ['fecha' => '2026-03-10', 'monto' => '20', 'medio' => MedioPago::Efectivo]);

        $page()->assertSchemaStateSet(['monto' => '39.00']);
    }

    public function test_the_sale_shows_its_payments_as_a_table(): void
    {
        $venta = $this->emitir($this->credito([['59', '2026-04-10'], ['59', '2026-05-10']]))->venta;
        $cobros = app(CobroService::class);
        $anulado = $cobros->registrar($venta, ['fecha' => '2026-03-10', 'monto' => '20', 'medio' => MedioPago::Efectivo, 'referencia' => 'OP-1']);
        $cobros->anular($anulado);
        $cobros->registrar($venta, ['fecha' => '2026-03-10', 'monto' => '59', 'medio' => MedioPago::Efectivo, 'referencia' => 'OP-2']);

        Livewire::test(ViewVenta::class, ['record' => $venta->id])
            ->assertSeeInOrder(['Fecha', 'Medio', 'Monto', 'N.° de operación', 'Vuelto', 'Situación'])
            ->assertSeeInOrder(['PEN 20.00', 'OP-1', 'Anulado'])
            ->assertSeeInOrder(['PEN 59.00', 'OP-2', 'Vigente']);
    }
}
