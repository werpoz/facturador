<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\MedioPago;
use App\Enums\TipoComprobante;
use App\Enums\TipoDocumentoIdentidad;
use App\Filament\Pages\PuntoDeVenta;
use App\Filament\Resources\Comprobantes\Pages\CreateComprobante;
use App\Http\Controllers\ImprimirComprobanteController;
use App\Models\Comprobante;
use App\Models\DetraccionCodigo;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use App\Services\Facturacion\EmisionService;
use App\Services\Facturacion\Gior\GiorDocumento;
use App\Services\Pedidos\PedidoService;
use App\Services\Ventas\AnticipoService;
use App\Services\Ventas\CobroService;
use App\Services\Ventas\VentaRapidaService;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** A service with code 022 (12%) priced at S/ 1,180.00 with IGV. */
class DetraccionTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 09:00');
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->empresa->update(['cuenta_detraccion' => '00-059-001280']);
        $this->actingAs(User::oldest('id')->first());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    private function servicio(string $codigo = '022'): Producto
    {
        return $this->empresa->productos()->create([
            'descripcion' => "Servicio {$codigo}", 'unidad_medida' => 'ZZ', 'precio_unitario' => '1000',
            'tipo_afectacion_igv' => '10', 'controla_stock' => false, 'detraccion_codigo' => $codigo,
        ]);
    }

    private function linea(string $precio, ?Producto $producto = null): array
    {
        $producto ??= $this->servicio();

        return [
            'producto_id' => $producto->id, 'codigo' => null, 'descripcion' => $producto->descripcion,
            'unidad_medida' => 'ZZ', 'cantidad' => '1', 'precio_unitario' => $precio, 'tipo_afectacion_igv' => '10',
            'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
        ];
    }

    private function borrador(string $precio = '1180', array $datos = [], string $serie = 'F001', ?array $lineas = null): Comprobante
    {
        $serie = $this->empresa->series()->where('serie', $serie)->firstOrFail();
        $tipo = $serie->tipo_comprobante === TipoComprobante::Factura ? TipoDocumentoIdentidad::Ruc : TipoDocumentoIdentidad::Dni;

        $c = $this->empresa->comprobantes()->create($datos + [
            'cliente_id' => $this->empresa->clientes()->where('tipo_documento', $tipo)->firstOrFail()->id,
            'serie_id' => $serie->id, 'serie' => $serie->serie, 'tipo_comprobante' => $serie->tipo_comprobante,
            'fecha_emision' => today(), 'moneda' => 'PEN', 'forma_pago' => 'Contado', 'estado' => 'borrador',
        ]);
        foreach ($lineas ?? [$this->linea($precio)] as $linea) {
            $c->items()->create($linea);
        }

        return app(EmisionService::class)->recalcular($c);
    }

    private function emitir(Comprobante $c): Comprobante
    {
        return app(EmisionService::class)->emitir($c)->refresh();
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

    public function test_a_service_invoice_over_700_is_detracted_and_rounded_to_whole_soles(): void
    {
        $c = $this->emitir($this->borrador());

        $this->assertTrue($c->sujeto_detraccion);
        $this->assertSame(['022', '00-059-001280'], [$c->detraccion_codigo, $c->detraccion_cuenta]);
        // 12% of 1,180.00 is 141.60: the deposit has no decimals
        $this->assertSame(['142.00', '142.00'], [$c->detraccion_monto, $c->detraccion_retenido]);
        $this->assertSame('1038.00', $c->netoACobrar());
    }

    public function test_exactly_700_is_not_detracted(): void
    {
        $c = $this->borrador('700');

        $this->assertFalse($c->sujeto_detraccion);
        $this->assertSame('700.00', $c->netoACobrar());
        $this->assertTrue($this->borrador('700.01')->sujeto_detraccion);
    }

    public function test_a_receipt_never_carries_a_detraction(): void
    {
        $c = $this->emitir($this->borrador('1180', ['sujeto_detraccion' => true, 'detraccion_codigo' => '022'], 'B001'));

        $this->assertFalse($c->sujeto_detraccion);
        $this->assertSame(['0.00', null], [$c->detraccion_monto, $c->detraccion_codigo]);
    }

    public function test_the_user_can_turn_it_off_with_a_reason(): void
    {
        $c = $this->emitir($this->borrador('1180', ['detraccion_omitida_motivo' => 'Cliente no domiciliado']));

        $this->assertFalse($c->sujeto_detraccion);
        $this->assertSame('1180.00', $c->netoACobrar());
    }

    public function test_a_dollar_invoice_is_detracted_in_soles_with_the_rate_of_the_day(): void
    {
        $c = $this->emitir($this->borrador('300', ['moneda' => 'USD', 'tipo_cambio' => '3.75']));

        // US$ 300 = S/ 1,125.00; 12% = S/ 135; the client keeps back US$ 36.00
        $this->assertSame(['135.00', '36.00', '264.00'], [$c->detraccion_monto, $c->detraccion_retenido, $c->netoACobrar()]);
    }

    public function test_a_dollar_invoice_without_rate_cannot_be_issued(): void
    {
        $c = $this->borrador('300', ['moneda' => 'USD']);

        $this->assertStringContainsString('tipo de cambio', $this->error(fn () => $this->emitir($c)));
    }

    public function test_instalments_must_add_up_to_the_net_amount(): void
    {
        $mal = $this->borrador('1180', ['forma_pago' => 'Credito']);
        $mal->cuotas()->create(['monto' => '1180', 'fecha' => today()->addMonth()]);
        $this->assertStringContainsString('1038.00', $this->error(fn () => $this->emitir($mal)));

        $bien = $this->borrador('1180', ['forma_pago' => 'Credito']);
        $bien->cuotas()->create(['monto' => '1038', 'fecha' => today()->addMonth()]);
        $this->assertNotNull($this->emitir($bien)->correlativo);
    }

    public function test_the_issuer_only_collects_the_net_amount(): void
    {
        $c = $this->borrador('1180', ['forma_pago' => 'Credito']);
        $c->cuotas()->create(['monto' => '1038', 'fecha' => today()->addMonth()]);
        $venta = $this->emitir($c)->venta;

        $this->assertSame('1038.00', (string) $venta->saldo());
        app(CobroService::class)->registrar($venta, ['fecha' => today()->toDateString(), 'monto' => '1038', 'medio' => 'efectivo']);

        $venta = $venta->fresh();
        $this->assertSame('0.00', (string) $venta->saldo());
        $this->assertFalse($venta->newQuery()->porCobrar()->whereKey($venta->id)->exists());
    }

    public function test_a_company_without_account_cannot_issue_it(): void
    {
        $this->empresa->update(['cuenta_detraccion' => null]);

        $this->assertStringContainsString('cuenta de detracciones', $this->error(fn () => $this->emitir($this->borrador())));
    }

    public function test_an_inactive_code_cannot_be_issued(): void
    {
        $c = $this->borrador('1180', [], 'F001', [$this->linea('1180', $this->servicio('999'))]);

        $this->assertStringContainsString('código de detracción', $this->error(fn () => $this->emitir($c)));
    }

    public function test_two_different_codes_block_the_invoice(): void
    {
        $c = $this->borrador('0', [], 'F001', [$this->linea('500', $this->servicio('022')), $this->linea('500', $this->servicio('037'))]);

        $this->assertStringContainsString('códigos de detracción distintos', $this->error(fn () => $this->emitir($c)));
    }

    public function test_it_cannot_be_forced_on_an_operation_of_700_or_less(): void
    {
        $c = $this->borrador('500', ['sujeto_detraccion' => true]);

        $this->assertStringContainsString('700', $this->error(fn () => $this->emitir($c)));
    }

    public function test_advances_and_final_invoice_are_each_detracted_on_their_own_amount(): void
    {
        $servicio = $this->servicio();
        $cliente = $this->empresa->clientes()->where('tipo_documento', TipoDocumentoIdentidad::Ruc)->firstOrFail();
        $pedido = app(PedidoService::class)->crear($this->empresa, ['cliente_id' => $cliente->id], [$this->linea('1180', $servicio)]);
        $serie = $this->empresa->series()->where('serie', 'F001')->value('id');

        // 354.00 is under the threshold, but the operation it belongs to is not
        $anticipo = $this->emitir(app(AnticipoService::class)->crear($pedido, TipoComprobante::Factura, $serie, '354'));
        $final = $this->emitir(app(PedidoService::class)->convertir($pedido->fresh(), TipoComprobante::Factura, $serie));

        $this->assertSame(['354.00', '42.00'], [$anticipo->total, $anticipo->detraccion_monto]);
        $this->assertSame(['826.00', '99.00'], [$final->total, $final->detraccion_monto]);
    }

    public function test_the_issued_values_survive_a_change_in_the_table(): void
    {
        $c = $this->emitir($this->borrador());
        DetraccionCodigo::query()->where('codigo', '022')->update(['porcentaje' => 4]);
        $this->empresa->update(['cuenta_detraccion' => '11-111']);

        $this->assertSame(['142.00', '00-059-001280'], [$c->fresh()->detraccion_monto, $c->fresh()->detraccion_cuenta]);
    }

    public function test_the_provider_json_declares_the_detraction(): void
    {
        $c = $this->borrador('1180', ['forma_pago' => 'Credito']);
        $c->cuotas()->create(['monto' => '1038', 'fecha' => today()->addMonth()]);
        $json = app(GiorDocumento::class)->construir($this->emitir($c));

        $this->assertSame('1001', $json['tipo_operacion']);
        $this->assertSame([['codigo' => '2006', 'descripcion' => 'Operación sujeta a detracción']], $json['leyendas']);
        $this->assertSame([
            'codigo_bien_o_servicio' => '022', 'numero_cuenta_banco_nacion' => '00-059-001280',
            'medio_pago' => '001', 'monto' => '142.00', 'tasa_o_porcentaje' => '12.000',
        ], $json['detraccion']);
        $this->assertSame('1180.00', $json['total']);
        $this->assertSame('1038.00', $json['forma_pago_credito']['monto_neto_pendiente_pago']);
    }

    public function test_the_provider_json_of_a_plain_invoice_is_unchanged(): void
    {
        $json = app(GiorDocumento::class)->construir($this->emitir($this->borrador('700')));

        $this->assertSame('0101', $json['tipo_operacion']);
        $this->assertArrayNotHasKey('leyendas', $json);
        $this->assertArrayNotHasKey('detraccion', $json);
    }

    public function test_the_print_shows_total_detraction_and_net(): void
    {
        $dolares = $this->emitir($this->borrador('300', ['moneda' => 'USD', 'tipo_cambio' => '3.75']));
        $html = ImprimirComprobanteController::hoja($dolares, 'a4', null)->render();

        foreach (['Operación sujeta a detracción', '00-059-001280', 'S/ 135.00', 'US$ 36.00', 'US$ 264.00', 'US$ 300.00'] as $texto) {
            $this->assertStringContainsString($texto, $html);
        }
    }

    public function test_the_form_turns_it_on_by_itself_and_asks_why_when_turned_off(): void
    {
        $servicio = $this->servicio();
        $cliente = $this->empresa->clientes()->where('tipo_documento', TipoDocumentoIdentidad::Ruc)->firstOrFail();

        $pagina = Livewire::test(CreateComprobante::class)
            ->set('data.tipo_comprobante', '01')
            ->set('data.serie_id', $this->empresa->series()->where('serie', 'F001')->value('id'))
            ->set('data.cliente_id', $cliente->id);
        $linea = array_key_first($pagina->get('data.items'));

        $pagina->set("data.items.{$linea}.producto_id", $servicio->id)
            ->assertSet('data.sujeto_detraccion', true)
            ->assertSet('data.detraccion_codigo', '022')
            ->assertSee('S/ 142.00')
            ->assertSee('S/ 1,038.00')
            ->set('data.sujeto_detraccion', false)
            ->call('create')
            ->assertHasFormErrors(['detraccion_omitida_motivo'])
            ->set('data.detraccion_omitida_motivo', 'Cliente no domiciliado')
            ->call('create')
            ->assertHasNoFormErrors();

        $c = Comprobante::query()->latest('id')->first();
        $this->assertFalse($c->sujeto_detraccion);
        $this->assertSame('Cliente no domiciliado', $c->detraccion_omitida_motivo);
    }

    public function test_the_form_has_no_switch_on_a_receipt_and_turns_it_off_under_the_threshold(): void
    {
        $pagina = Livewire::test(CreateComprobante::class)->set('data.tipo_comprobante', '03');
        $pagina->assertDontSee('Sujeta a detracción');

        $pagina->set('data.tipo_comprobante', '01');
        $linea = array_key_first($pagina->get('data.items'));
        $pagina->set("data.items.{$linea}.producto_id", $this->servicio()->id)
            ->assertSet('data.sujeto_detraccion', true)
            ->set("data.items.{$linea}.precio_unitario", '700')
            ->assertSet('data.sujeto_detraccion', false);
    }

    public function test_the_point_of_sale_collects_only_the_net_amount(): void
    {
        $cliente = $this->empresa->clientes()->where('tipo_documento', TipoDocumentoIdentidad::Ruc)->firstOrFail();
        $c = app(VentaRapidaService::class)->registrar($this->empresa, TipoComprobante::Factura, $cliente->id,
            [['producto_id' => $this->servicio()->id, 'cantidad' => 1]], MedioPago::Efectivo, '1100');

        $pago = $c->refresh()->venta->pagos()->sole();
        $this->assertSame(['1038.00', '1100.00', '62.00'], [(string) $pago->monto, (string) $pago->recibido, (string) $pago->vuelto]);
    }

    public function test_a_corrected_copy_asks_for_the_exchange_rate_again(): void
    {
        $original = $this->emitir($this->borrador('300', ['moneda' => 'USD', 'tipo_cambio' => '3.75']));
        $original->forceFill(['estado' => EstadoComprobante::Rechazado])->saveQuietly();
        $this->travelTo('2026-03-20 09:00');

        $this->assertNull(app(EmisionService::class)->duplicar($original->fresh())->tipo_cambio);
    }

    public function test_the_threshold_of_an_edited_order_invoice_is_its_own_total(): void
    {
        $servicio = $this->servicio();
        $cliente = $this->empresa->clientes()->where('tipo_documento', TipoDocumentoIdentidad::Ruc)->firstOrFail();
        $pedido = app(PedidoService::class)->crear($this->empresa, ['cliente_id' => $cliente->id], [$this->linea('1180', $servicio)]);
        $c = app(PedidoService::class)->convertir($pedido, TipoComprobante::Factura, $this->empresa->series()->where('serie', 'F001')->value('id'));
        $c->items()->first()->update(['precio_unitario' => '500']);
        $c->update(['sujeto_detraccion' => false]);

        $this->assertFalse(app(EmisionService::class)->recalcular($c)->sujeto_detraccion);
    }

    /** @return array{0: Testable, 1: list<string>} */
    private function paginaCon(Producto ...$productos): array
    {
        $cliente = $this->empresa->clientes()->where('tipo_documento', TipoDocumentoIdentidad::Ruc)->firstOrFail();
        $pagina = Livewire::test(CreateComprobante::class)
            ->set('data.tipo_comprobante', '01')
            ->set('data.serie_id', $this->empresa->series()->where('serie', 'F001')->value('id'))
            ->set('data.cliente_id', $cliente->id);

        foreach ($productos as $i => $producto) {
            if ($i > 0) {
                $pagina->callAction(TestAction::make('add')->schemaComponent('items'));
            }
            $linea = array_key_last($pagina->get('data.items'));
            $pagina->set("data.items.{$linea}.producto_id", $producto->id);
        }

        return [$pagina, array_keys($pagina->get('data.items'))];
    }

    private function borrarLinea($pagina, string $linea): void
    {
        $pagina->callAction(TestAction::make('delete')->schemaComponent('items')->arguments(['item' => $linea]));
    }

    public function test_removing_the_only_detractable_line_turns_the_switch_off(): void
    {
        $sinCodigo = $this->servicio();
        $sinCodigo->update(['detraccion_codigo' => null]);
        [$pagina, $lineas] = $this->paginaCon($this->servicio('022'), $sinCodigo);

        $this->borrarLinea($pagina, $lineas[0]);

        $pagina->assertSet('data.sujeto_detraccion', false)->assertSet('data.detraccion_codigo', null);
    }

    public function test_the_code_follows_the_lines_that_remain(): void
    {
        [$pagina, $lineas] = $this->paginaCon($this->servicio('022'), $this->servicio('037'));

        $this->borrarLinea($pagina, $lineas[0]);

        $pagina->assertSet('data.sujeto_detraccion', true)->assertSet('data.detraccion_codigo', '037');
    }

    public function test_swapping_the_product_for_a_plain_one_turns_the_switch_off(): void
    {
        $sinCodigo = $this->servicio();
        $sinCodigo->update(['detraccion_codigo' => null]);
        [$pagina, $lineas] = $this->paginaCon($this->servicio('022'));

        $pagina->set("data.items.{$lineas[0]}.producto_id", $sinCodigo->id)
            ->assertSet('data.sujeto_detraccion', false)->assertSet('data.detraccion_codigo', null);
    }

    public function test_the_point_of_sale_screen_shows_and_gives_change_on_the_net(): void
    {
        $cliente = $this->empresa->clientes()->where('tipo_documento', TipoDocumentoIdentidad::Ruc)->firstOrFail();

        $pos = Livewire::test(PuntoDeVenta::class)
            ->set('tipo', '01')
            ->set('clienteId', $cliente->id)
            ->call('agregar', $this->servicio()->id)
            ->set('medio', 'efectivo')
            ->set('recibido', '1100')
            ->assertSee('Detracción')
            ->assertSee('S/ 1,038.00')
            ->assertSee('Vuelto')
            ->assertDontSee('Falta');

        $this->assertSame(62.0, $pos->instance()->vuelto);
        $this->assertSame('1038.00', $pos->instance()->billetes[0]);
    }
}
