<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoPedido;
use App\Enums\EstadoVenta;
use App\Enums\TipoComprobante;
use App\Enums\TipoDocumentoIdentidad;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\Comprobantes\Pages\CreateComprobante;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Filament\Resources\Ventas\Pages\ListVentas;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Filament\Resources\Ventas\VentaResource;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Pedido;
use App\Models\User;
use App\Services\Facturacion\BajaService;
use App\Services\Facturacion\EmisionService;
use App\Services\Facturacion\Gior\GiorDocumento;
use App\Services\Pedidos\PedidoService;
use App\Services\Ventas\AnticipoService;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** A S/ 1,180.00 service order (1,000.00 + IGV) collected with advances. */
class AnticipoTest extends TestCase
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

    private function pedido(): Pedido
    {
        $cliente = $this->empresa->clientes()->where('tipo_documento', TipoDocumentoIdentidad::Ruc)->firstOrFail();

        return app(PedidoService::class)->crear($this->empresa, ['cliente_id' => $cliente->id], [[
            'producto_id' => null, 'codigo' => null, 'descripcion' => 'Página web', 'unidad_medida' => 'ZZ',
            'cantidad' => '1', 'precio_unitario' => '1180', 'tipo_afectacion_igv' => '10',
        ]]);
    }

    private function serie(string $serie = 'F001'): int
    {
        return $this->empresa->series()->where('serie', $serie)->value('id');
    }

    private function borradorAnticipo(Pedido $pedido, string $monto): Comprobante
    {
        return app(AnticipoService::class)->crear($pedido, TipoComprobante::Factura, $this->serie(), $monto);
    }

    private function emitir(Comprobante $c): Comprobante
    {
        return app(EmisionService::class)->emitir($c)->refresh();
    }

    private function anticipo(Pedido $pedido, string $monto): Comprobante
    {
        return $this->emitir($this->borradorAnticipo($pedido, $monto));
    }

    private function final(Pedido $pedido): Comprobante
    {
        return app(PedidoService::class)->convertir($pedido->fresh(), TipoComprobante::Factura, $this->serie());
    }

    private function error(callable $accion): string
    {
        try {
            $accion();
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->implode(' ');
        }

        $this->fail('Expected a validation error.');
    }

    public function test_an_advance_invoice_carries_igv_on_its_amount_only(): void
    {
        $anticipo = $this->anticipo($this->pedido(), '354');

        $this->assertTrue($anticipo->es_anticipo);
        $this->assertSame(['300.00', '54.00', '354.00'], [$anticipo->op_gravadas, $anticipo->igv, $anticipo->total]);
        $this->assertNull($anticipo->items->sole()->producto_id);
        $this->assertSame(EstadoComprobante::Aceptado, $anticipo->estado);
    }

    public function test_one_advance_is_deducted_from_the_final_invoice(): void
    {
        $pedido = $this->pedido();
        $anticipo = $this->anticipo($pedido, '354');

        $final = $this->emitir($this->final($pedido));

        $this->assertSame(['700.00', '126.00', '826.00', '354.00'], [$final->op_gravadas, $final->igv, $final->total, $final->total_anticipos]);
        $this->assertSame('826.00', $final->venta->total);

        $doc = app(GiorDocumento::class)->construir($final);
        $this->assertSame('1000.00', $doc['total_valor_venta']);
        $this->assertSame('1180.00', $doc['subtotal_venta']);
        $this->assertSame('826.00', $doc['total']);
        $this->assertSame('354.00', $doc['total_anticipos']);
        $this->assertSame([[
            'monto' => '354.00', 'fecha_pago' => '2026-03-10', 'numeracion' => $anticipo->numero,
            'tipo_documento' => '02', 'numero_ruc_emisor' => $this->empresa->ruc,
        ]], $doc['anticipos']);
        $this->assertSame([[
            'indicador_cargo_descuento' => false, 'codigo_cargo_descuento' => '04', 'factor_cargo_descuento' => '0.30000',
            'monto_cargo_descuento' => '300.00', 'monto_base_cargo_descuento' => '1000.00',
        ]], $doc['cargos_descuentos']);
    }

    public function test_several_advances_are_all_deducted(): void
    {
        $pedido = $this->pedido();
        $this->anticipo($pedido, '354');
        $this->anticipo($pedido, '236');

        $final = $this->emitir($this->final($pedido));

        $this->assertSame(['500.00', '590.00', '590.00'], [$final->op_gravadas, $final->total, $final->total_anticipos]);
        $this->assertCount(2, app(GiorDocumento::class)->construir($final)['anticipos']);
    }

    public function test_a_credit_final_invoice_without_advances(): void
    {
        $final = $this->final($this->pedido());
        $final->update(['forma_pago' => 'Credito']);
        $final->cuotas()->create(['monto' => '1180', 'fecha' => '2026-04-10']);

        $this->assertSame('1180.00', $this->emitir($final)->total);
    }

    public function test_instalments_after_advances_must_equal_what_is_left(): void
    {
        $pedido = $this->pedido();
        $this->anticipo($pedido, '354');
        $final = $this->final($pedido);
        $final->update(['forma_pago' => 'Credito']);
        $final->cuotas()->create(['monto' => '413', 'fecha' => '2026-04-10']);
        $cuota = $final->cuotas()->create(['monto' => '767', 'fecha' => '2026-05-10']); // adds up to the full 1,180

        $this->assertStringContainsString('suman', $this->error(fn () => $this->emitir($final)));
        $this->assertNull($final->fresh()->correlativo);

        $cuota->update(['monto' => '413']);
        $doc = app(GiorDocumento::class)->construir($this->emitir($final));
        $this->assertSame('826.00', $doc['forma_pago_credito']['monto_neto_pendiente_pago']);
        $this->assertCount(2, $doc['forma_pago_credito']['cuotas']);
    }

    public function test_advances_cannot_reach_the_order_total(): void
    {
        $pedido = $this->pedido();
        $this->anticipo($pedido, '1000');

        $this->assertStringContainsString('menos que', $this->error(fn () => $this->borradorAnticipo($pedido, '180')));
        $this->assertNotNull($this->borradorAnticipo($pedido, '179.99'));
    }

    public function test_an_advance_of_another_company_is_refused(): void
    {
        $pedido = $this->pedido();
        $ajeno = $this->anticipo($pedido, '354');
        $otra = Empresa::create(['ruc' => '20600000001', 'razon_social' => 'Otra']);
        Comprobante::sinProteccion(fn () => Comprobante::query()->whereKey($ajeno->id)->update(['empresa_id' => $otra->id]));
        $final = $this->final($pedido);

        $this->assertStringContainsString('otra empresa', $this->error(fn () => app(AnticipoService::class)->aplicar($final, $ajeno->fresh())));
        $this->assertSame(0, $final->anticiposAplicados()->count());
    }

    /** The real race is covered on MySQL by tests/Concurrencia/anticipo_en_paralelo.php. */
    public function test_an_advance_is_used_by_one_document_only(): void
    {
        $pedido = $this->pedido();
        $anticipo = $this->anticipo($pedido, '354');
        $primera = $this->final($pedido);
        $segunda = $primera->replicate();
        $segunda->save();
        foreach ($primera->items as $item) {
            $segunda->items()->create($item->replicate(['comprobante_id'])->toArray());
        }
        app(AnticipoService::class)->aplicar($segunda, $anticipo);
        app(EmisionService::class)->recalcular($segunda);

        $this->emitir($primera);

        $this->assertStringContainsString('ya se aplicó', $this->error(fn () => $this->emitir($segunda)));
    }

    public function test_the_final_invoice_waits_for_an_advance_that_is_not_accepted_yet(): void
    {
        $pedido = $this->pedido();
        $anticipo = $this->anticipo($pedido, '354');
        $anticipo->update(['estado' => EstadoComprobante::Pendiente]);
        $final = $this->final($pedido);

        $this->assertStringContainsString($anticipo->numero, $this->error(fn () => $this->emitir($final)));
    }

    public function test_an_applied_advance_cannot_be_credited_and_holds_its_order(): void
    {
        $pedido = $this->pedido();
        $anticipo = $this->anticipo($pedido, '354');
        $this->assertFalse($pedido->fresh()->anulable());
        $this->emitir($this->final($pedido));

        $nota = $this->empresa->comprobantes()->create([
            'cliente_id' => $anticipo->cliente_id, 'serie_id' => $this->serie('FC01'), 'serie' => 'FC01',
            'tipo_comprobante' => TipoComprobante::NotaCredito, 'fecha_emision' => today(), 'estado' => EstadoComprobante::Borrador,
            'comprobante_referencia_id' => $anticipo->id, 'motivo_codigo' => '01', 'motivo_descripcion' => 'Anulación',
        ]);
        $nota->items()->create($anticipo->items->sole()->replicate(['comprobante_id'])->toArray());

        $this->assertStringContainsString('ya se descontó', $this->error(fn () => $this->emitir($nota)));
    }

    public function test_the_order_screen_creates_the_advance_and_the_print_shows_the_deduction(): void
    {
        $pedido = $this->pedido();

        Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
            ->callAction('anticipo', ['tipo_comprobante' => '01', 'serie_id' => $this->serie(), 'monto' => 354])
            ->assertHasNoActionErrors();

        $anticipo = $this->emitir(Comprobante::latest('id')->firstOrFail());
        $final = $this->emitir($this->final($pedido));

        $this->get(route('comprobantes.imprimir', $final))->assertOk()
            ->assertSee('Anticipo '.$anticipo->numero)->assertSee('826.00');
    }

    public function test_a_final_invoice_edited_below_its_advances_is_refused(): void
    {
        $pedido = $this->pedido();
        $this->anticipo($pedido, '354');
        $final = $this->final($pedido);

        // The line stops covering the taxed advance: cheaper, or another kind of IGV
        foreach ([['precio_unitario' => '200'], ['precio_unitario' => '1180', 'tipo_afectacion_igv' => '20']] as $cambio) {
            $final->items()->first()->update($cambio);
            $this->assertStringContainsString('anticipos', $this->error(fn () => $this->emitir($final->fresh())));
            $this->assertNull($final->fresh()->correlativo);
        }

        // Saved as it is, the draft can still be looked at
        app(EmisionService::class)->recalcular($final);
        $this->get(route('comprobantes.imprimir', $final))->assertOk();
    }

    public function test_an_advance_has_a_single_line(): void
    {
        $borrador = $this->borradorAnticipo($this->pedido(), '354');
        $borrador->items()->create($borrador->items->sole()->replicate(['comprobante_id'])->toArray());

        $this->assertStringContainsString('una sola línea', $this->error(fn () => $this->emitir($borrador->fresh())));
    }

    public function test_a_seller_issues_an_advance(): void
    {
        $pedido = $this->pedido();
        $this->actingAs(User::where('email', 'vendedor@demo.pe')->firstOrFail());

        $this->assertSame(EstadoComprobante::Aceptado, $this->anticipo($pedido, '354')->estado);
    }

    public function test_a_fully_credited_advance_frees_its_order(): void
    {
        $pedido = $this->pedido();
        $anticipo = $this->anticipo($pedido, '354');
        $this->assertStringContainsString('anticipos', $this->error(fn () => app(PedidoService::class)->anular($pedido->fresh())));

        $nota = $this->empresa->comprobantes()->create([
            'cliente_id' => $anticipo->cliente_id, 'serie_id' => $this->serie('FC01'), 'serie' => 'FC01',
            'tipo_comprobante' => TipoComprobante::NotaCredito, 'fecha_emision' => today(), 'estado' => EstadoComprobante::Borrador,
            'comprobante_referencia_id' => $anticipo->id, 'motivo_codigo' => '01', 'motivo_descripcion' => 'Anulación',
        ]);
        $nota->items()->create($anticipo->items->sole()->replicate(['comprobante_id'])->toArray());
        $this->emitir($nota);

        app(PedidoService::class)->anular($pedido->fresh());

        $this->assertSame(EstadoPedido::Anulado, $pedido->fresh()->estado);
    }

    /** Notes have no instalments and no due-date field: "Crédito" must not strand them. */
    public function test_a_credit_note_marked_as_credit_needs_no_due_date(): void
    {
        $factura = $this->emitir($this->final($this->pedido()));
        $nota = $this->empresa->comprobantes()->create([
            'cliente_id' => $factura->cliente_id, 'serie_id' => $this->serie('FC01'), 'serie' => 'FC01', 'forma_pago' => 'Credito',
            'tipo_comprobante' => TipoComprobante::NotaCredito, 'fecha_emision' => today(), 'estado' => EstadoComprobante::Borrador,
            'comprobante_referencia_id' => $factura->id, 'motivo_codigo' => '01', 'motivo_descripcion' => 'Anulación',
        ]);
        $nota->items()->create($factura->items->sole()->replicate(['comprobante_id'])->toArray());

        $this->assertNotNull($this->emitir($nota)->correlativo);
    }

    public function test_the_order_shows_what_was_advanced_and_what_is_left(): void
    {
        $pedido = $this->pedido();
        $this->anticipo($pedido, '354');
        $this->borradorAnticipo($pedido, '100'); // a draft is not money received yet

        Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
            ->assertSeeInOrder(['Adelantado', 'S/ 354.00', 'Falta cobrar', 'S/ 826.00', 'En borrador', 'S/ 100.00']);
    }

    public function test_the_order_links_to_each_advance(): void
    {
        $pedido = $this->pedido();
        $anticipo = $this->anticipo($pedido, '354');

        Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
            ->assertSee($anticipo->numero)
            ->assertSeeHtml(ComprobanteResource::getUrl('view', ['record' => $anticipo]))
            ->assertSeeHtml(route('comprobantes.imprimir', $anticipo));
    }

    public function test_the_advances_fix_the_document_type_of_the_rest_of_the_order(): void
    {
        $pedido = $this->pedido();
        $this->anticipo($pedido, '354');
        $boleta = $this->serie('B001');

        $this->assertStringContainsString('Factura', $this->error(fn () => app(PedidoService::class)->convertir($pedido->fresh(), TipoComprobante::Boleta, $boleta)));
        $this->assertStringContainsString('Factura', $this->error(fn () => app(AnticipoService::class)->crear($pedido->fresh(), TipoComprobante::Boleta, $boleta, '100')));
        $this->assertNull($pedido->fresh()->comprobante_id);

        // The order screen only offers that type, already chosen
        Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
            ->mountAction('convertir')
            ->assertSchemaStateSet(['tipo_comprobante' => TipoComprobante::Factura->value, 'serie_id' => $this->serie()]);
    }

    public function test_the_order_shows_its_drafts_and_leads_back_to_them(): void
    {
        $pedido = $this->pedido();
        $borrador = $this->final($pedido); // no advances: converted and left as a draft
        $editar = ComprobanteResource::getUrl('edit', ['record' => $borrador]);

        Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
            ->assertSeeInOrder(['Comprobantes', 'Comprobante final', 'F001-(borrador)'])
            ->assertSeeHtml($editar)
            ->assertActionVisible('continuar')
            ->assertActionHasUrl('continuar', $editar);

        $this->emitir($borrador);

        Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
            ->assertSee($borrador->fresh()->numero)
            ->assertActionHidden('continuar');
    }

    public function test_the_balance_after_an_advance_is_collected_by_instalments(): void
    {
        $pedido = $this->pedido();
        $this->anticipo($pedido, '354');
        $final = $this->final($pedido);
        $final->update(['forma_pago' => 'Credito']);
        $final->cuotas()->create(['monto' => '413', 'fecha' => '2026-04-10']);
        $final->cuotas()->create(['monto' => '413', 'fecha' => '2026-05-10']);
        $venta = $this->emitir($final)->venta;

        $this->assertSame('826.00', (string) $venta->saldo());
        Livewire::test(ViewVenta::class, ['record' => $venta->id])
            ->mountAction('registrarPago')
            ->assertSchemaStateSet(['monto' => '413.00'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $venta = $venta->fresh();
        $this->assertSame('413.00', (string) $venta->saldo());
        $this->assertSame(['0.00', '413.00'], $venta->cuotas()->pluck('saldo')->all());
    }

    public function test_the_advance_and_final_sales_point_to_each_other_through_the_order(): void
    {
        $pedido = $this->pedido();
        $anticipo = $this->anticipo($pedido, '354');
        $final = $this->emitir($this->final($pedido));
        $url = fn (Comprobante $c) => VentaResource::getUrl('view', ['record' => $c->venta_id]);

        Livewire::test(ViewVenta::class, ['record' => $anticipo->venta_id])
            ->assertSee("Anticipo de {$pedido->codigo}")
            ->assertSeeInOrder(['Ventas del mismo pedido', 'Anticipo', $anticipo->numero, 'Comprobante final', $final->numero])
            ->assertSeeHtml($url($final))
            ->assertSeeHtml(ComprobanteResource::getUrl('view', ['record' => $final]))
            ->assertSeeHtml(PedidoResource::getUrl('view', ['record' => $pedido]));

        Livewire::test(ViewVenta::class, ['record' => $final->venta_id])
            ->assertSee("Comprobante final de {$pedido->codigo}")
            ->assertSeeHtml($url($anticipo));

        Livewire::test(ListVentas::class)
            ->assertSee("Anticipo de {$pedido->codigo}")
            ->assertSee("Comprobante final de {$pedido->codigo}");
    }

    /** The note as the screen builds it from the document it voids. */
    private function creditNote(Comprobante $ref): Comprobante
    {
        Livewire::withQueryParams(['referencia' => $ref->id, 'tipo' => '07', 'motivo' => '01'])
            ->test(CreateComprobante::class)
            ->call('create')
            ->assertHasNoFormErrors();

        return Comprobante::latest('id')->firstOrFail();
    }

    public function test_an_order_paid_with_an_advance_is_voided_one_document_at_a_time(): void
    {
        foreach ([[TipoComprobante::Factura, 'F001'], [TipoComprobante::Boleta, 'B001']] as [$tipo, $serie]) {
            $pedido = $this->pedido();
            $anticipo = $this->emitir(app(AnticipoService::class)->crear($pedido, $tipo, $this->serie($serie), '354'));
            $final = $this->emitir(app(PedidoService::class)->convertir($pedido->fresh(), $tipo, $this->serie($serie)));

            // In order: the advance waits for the document that deducted it
            $antes = $this->creditNote($anticipo);
            $this->assertStringContainsString($final->numero, $this->error(fn () => $this->emitir($antes)));

            $notaFinal = $this->emitir($this->creditNote($final));
            $this->assertSame(['826.00', '700.00', '126.00'], [$notaFinal->total, $notaFinal->op_gravadas, $notaFinal->igv]);
            $this->assertSame(EstadoVenta::Anulada, $final->venta->fresh()->estado);

            $notaAnticipo = $this->emitir($antes->fresh());
            $this->assertSame('354.00', $notaAnticipo->total);
            $this->assertSame(EstadoVenta::Anulada, $anticipo->venta->fresh()->estado);
            $this->assertSame('0.00', (string) app(AnticipoService::class)->adelantado($pedido->fresh()));
        }
    }

    public function test_a_partial_note_on_the_final_document_keeps_the_advance_locked(): void
    {
        $pedido = $this->pedido();
        $anticipo = $this->anticipo($pedido, '354');
        $final = $this->emitir($this->final($pedido));

        $parcial = $this->creditNote($final);
        $parcial->items()->first()->update(['precio_unitario' => '100']);
        $this->emitir($parcial->fresh());

        $this->assertStringContainsString('ya se descontó', $this->error(fn () => $this->emitir($this->creditNote($anticipo))));
    }

    public function test_the_note_of_the_final_document_matches_it_to_the_cent_on_large_quantities(): void
    {
        $cliente = $this->empresa->clientes()->where('tipo_documento', TipoDocumentoIdentidad::Ruc)->firstOrFail();
        $pedido = app(PedidoService::class)->crear($this->empresa, ['cliente_id' => $cliente->id], [[
            'producto_id' => null, 'codigo' => null, 'descripcion' => 'Volante', 'unidad_medida' => 'NIU',
            'cantidad' => '300', 'precio_unitario' => '3.93', 'tipo_afectacion_igv' => '10',
        ]]);
        $this->anticipo($pedido, '100'); // 1,079.00 left over 300 units does not divide evenly
        $final = $this->emitir($this->final($pedido));

        $nota = $this->emitir($this->creditNote($final));

        $this->assertSame('1079.00', $nota->total);
        $this->assertSame(300.0, (float) $nota->items->sum('cantidad'));
    }

    private function voidAtSunat(Comprobante $c): Comprobante
    {
        $bajas = app(BajaService::class);
        $bajas->procesar($bajas->solicitar($c, 'Anulación de la operación', auth()->id()));

        return $c->fresh();
    }

    public function test_the_order_is_also_voided_one_document_at_a_time_without_credit_notes(): void
    {
        foreach ([[TipoComprobante::Factura, 'F001'], [TipoComprobante::Boleta, 'B001']] as [$tipo, $serie]) {
            $pedido = $this->pedido();
            $anticipo = $this->emitir(app(AnticipoService::class)->crear($pedido, $tipo, $this->serie($serie), '354'));
            $final = $this->emitir(app(PedidoService::class)->convertir($pedido->fresh(), $tipo, $this->serie($serie)));

            $this->assertStringContainsString("anula primero {$final->numero}", $this->error(fn () => $this->voidAtSunat($anticipo)));

            foreach ([$final, $anticipo] as $documento) {
                $anulado = $this->voidAtSunat($documento);
                $this->assertSame(EstadoComprobante::Anulado, $anulado->estado);
                $this->assertSame(EstadoVenta::Anulada, $anulado->venta->estado);
            }
        }
    }

    /** The advance can be days older or newer than the final document, so each one picks its own way. */
    public function test_an_advance_can_be_voided_after_the_final_document_got_its_credit_note(): void
    {
        $pedido = $this->pedido();
        $anticipo = $this->anticipo($pedido, '354');
        $final = $this->emitir($this->final($pedido));
        $this->emitir($this->creditNote($final));

        $this->assertSame(EstadoComprobante::Anulado, $this->voidAtSunat($anticipo)->estado);
    }
}
