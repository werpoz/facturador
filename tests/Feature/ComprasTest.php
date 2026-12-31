<?php

namespace Tests\Feature;

use App\Enums\EstadoCompra;
use App\Enums\TipoMovimientoStock;
use App\Filament\Resources\Compras\CompraResource;
use App\Filament\Resources\Compras\Pages\CreateCompra;
use App\Filament\Resources\Compras\Pages\ViewCompra;
use App\Filament\Resources\Movimientos\Pages\ListMovimientos;
use App\Models\Compra;
use App\Models\Empresa;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\Compras\CompraService;
use App\Services\Inventario\StockService;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Compras: registrar la factura del proveedor suma stock; contado queda pagada, crédito queda por pagar. */
class ComprasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Proveedor $proveedor;

    private CompraService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->entrarComo('admin@demo.pe');
        $this->svc = app(CompraService::class);
        $this->proveedor = $this->empresa->proveedores()->firstOrCreate(
            ['tipo_documento' => '6', 'numero_documento' => '20111222333'],
            ['razon_social' => 'MAYORISTA TEST SAC'],
        );
    }

    private function entrarComo(string $email): void
    {
        $this->actingAs(User::where('email', $email)->firstOrFail());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    private function producto(string $codigo): Producto
    {
        return $this->empresa->productos()->where('codigo', $codigo)->firstOrFail();
    }

    private function stock(string $codigo): string
    {
        return StockService::fmt($this->producto($codigo)->fresh()->stock);
    }

    /** @param array<string, mixed> $cambios */
    private function datos(array $cambios = []): array
    {
        return array_merge([
            'proveedor_id' => $this->proveedor->id,
            'tipo_documento' => '01',
            'serie' => 'F001',
            'numero' => '123',
            'fecha_emision' => '2026-12-01',
            'forma_pago' => 'credito',
            'fecha_vencimiento' => '2026-12-31',
            'items' => [
                ['producto_id' => $this->producto('P002')->id, 'cantidad' => '10', 'costo_unitario' => '23.60', 'tipo_afectacion_igv' => '10'],
                ['producto_id' => $this->producto('L001')->id, 'cantidad' => '2', 'costo_unitario' => '30.00', 'tipo_afectacion_igv' => '20'],
            ],
        ], $cambios);
    }

    public function test_compra_a_credito_calcula_totales_suma_stock_y_queda_por_pagar(): void
    {
        $compra = $this->svc->registrar($this->empresa, $this->datos());

        $this->assertSame('200.00', (string) $compra->op_gravadas);
        $this->assertSame('60.00', (string) $compra->op_exoneradas);
        $this->assertSame('36.00', (string) $compra->igv);
        $this->assertSame('296.00', (string) $compra->total);
        $this->assertSame('0.00', (string) $compra->pagado);
        $this->assertSame('296.00', (string) $compra->saldo);
        $this->assertSame(EstadoCompra::Pendiente, $compra->estado);
        $this->assertCount(2, $compra->items);

        $this->assertSame('50', $this->stock('P002'));   // 40 + 10
        $this->assertSame('5', $this->stock('L001'));    // 3 + 2

        $mov = MovimientoStock::where('compra_id', $compra->id)->where('producto_id', $this->producto('P002')->id)->sole();
        $this->assertSame(TipoMovimientoStock::Compra, $mov->tipo);
        $this->assertSame('10.0000', (string) $mov->cantidad);
    }

    public function test_compra_al_contado_registra_el_pago_y_queda_pagada(): void
    {
        $compra = $this->svc->registrar($this->empresa, $this->datos([
            'forma_pago' => 'contado', 'fecha_vencimiento' => null, 'medio_pago' => 'transferencia',
        ]));

        $this->assertSame(EstadoCompra::Pagada, $compra->estado);
        $this->assertSame('296.00', (string) $compra->pagado);
        $this->assertSame('0.00', (string) $compra->saldo);
        $this->assertDatabaseHas('pagos_compra', ['compra_id' => $compra->id, 'monto' => '296.00', 'medio' => 'transferencia']);
    }

    public function test_contado_exige_medio_de_pago(): void
    {
        $this->assertRechaza('medio_pago', fn () => $this->svc->registrar($this->empresa, $this->datos([
            'forma_pago' => 'contado', 'fecha_vencimiento' => null,
        ])));
    }

    public function test_credito_exige_vencimiento_no_anterior_a_la_emision(): void
    {
        $this->assertRechaza('fecha_vencimiento', fn () => $this->svc->registrar($this->empresa, $this->datos(['fecha_vencimiento' => null])));
        $this->assertRechaza('fecha_vencimiento', fn () => $this->svc->registrar($this->empresa, $this->datos(['fecha_vencimiento' => '2026-11-30'])));
    }

    public function test_no_se_registra_dos_veces_el_mismo_documento_del_proveedor(): void
    {
        $this->svc->registrar($this->empresa, $this->datos());

        $this->assertRechaza('numero', fn () => $this->svc->registrar($this->empresa, $this->datos(['numero' => '00000123'])));
        $this->assertSame('50', $this->stock('P002')); // el segundo intento no sumó nada
    }

    public function test_sin_items_o_con_cantidad_cero_no_se_registra(): void
    {
        $this->assertRechaza('items', fn () => $this->svc->registrar($this->empresa, $this->datos(['items' => []])));
        $this->assertRechaza('items', fn () => $this->svc->registrar($this->empresa, $this->datos(['items' => [
            ['producto_id' => $this->producto('P002')->id, 'cantidad' => '0', 'costo_unitario' => '10', 'tipo_afectacion_igv' => '10'],
        ]])));
        $this->assertSame(0, Compra::count());
    }

    public function test_un_servicio_sin_control_de_stock_no_mueve_el_kardex(): void
    {
        $compra = $this->svc->registrar($this->empresa, $this->datos(['items' => [
            ['producto_id' => $this->producto('S001')->id, 'cantidad' => '1', 'costo_unitario' => '118', 'tipo_afectacion_igv' => '10'],
        ]]));

        $this->assertSame('118.00', (string) $compra->total);
        $this->assertFalse(MovimientoStock::where('compra_id', $compra->id)->exists());
    }

    public function test_no_acepta_productos_ni_proveedores_de_otra_empresa(): void
    {
        $otra = Empresa::create(['ruc' => '20999999991', 'razon_social' => 'OTRA SAC']);
        // Directo en la base: con un tenant activo Filament asignaría la empresa actual al crear
        $ajeno = DB::table('proveedores')->insertGetId([
            'empresa_id' => $otra->id, 'tipo_documento' => '6', 'numero_documento' => '20555555551', 'razon_social' => 'AJENO',
        ]);
        $productoAjeno = DB::table('productos')->insertGetId([
            'empresa_id' => $otra->id, 'codigo' => 'X1', 'descripcion' => 'AJENO', 'unidad_medida' => 'NIU',
            'precio_unitario' => '1', 'tipo_afectacion_igv' => '10', 'controla_stock' => true, 'stock' => 0,
        ]);

        $this->assertRechaza('proveedor_id', fn () => $this->svc->registrar($this->empresa, $this->datos(['proveedor_id' => $ajeno])));
        $this->assertRechaza('items', fn () => $this->svc->registrar($this->empresa, $this->datos(['items' => [
            ['producto_id' => $productoAjeno, 'cantidad' => '1', 'costo_unitario' => '1', 'tipo_afectacion_igv' => '10'],
        ]])));
        $this->assertSame(0, Compra::count());
    }

    public function test_anular_una_compra_a_credito_devuelve_el_stock(): void
    {
        $compra = $this->svc->registrar($this->empresa, $this->datos());

        $this->svc->anular($compra, 'Factura registrada por error');

        $compra->refresh();
        $this->assertSame(EstadoCompra::Anulada, $compra->estado);
        $this->assertSame('0.00', (string) $compra->saldo);
        $this->assertSame('40', $this->stock('P002'));
        $this->assertSame('3', $this->stock('L001'));
        $this->assertTrue(MovimientoStock::where('compra_id', $compra->id)->where('tipo', TipoMovimientoStock::AnulacionCompra)->exists());
    }

    public function test_anular_una_compra_al_contado_anula_su_pago(): void
    {
        $compra = $this->svc->registrar($this->empresa, $this->datos([
            'forma_pago' => 'contado', 'fecha_vencimiento' => null, 'medio_pago' => 'efectivo',
        ]));

        $this->svc->anular($compra, 'Devolvimos la mercadería');

        $this->assertSame('0.00', (string) $compra->fresh()->pagado);
        $this->assertNotNull($compra->pagos()->sole()->anulado_at);
    }

    public function test_no_se_anula_si_esa_mercaderia_ya_se_vendio(): void
    {
        $compra = $this->svc->registrar($this->empresa, $this->datos());
        app(StockService::class)->registrarManual($this->producto('L001'), TipoMovimientoStock::Merma, '5', 'Se mojaron');

        $this->assertRechaza('items', fn () => $this->svc->anular($compra, 'Error'));

        $this->assertSame(EstadoCompra::Pendiente, $compra->fresh()->estado);
        $this->assertSame('50', $this->stock('P002')); // todo o nada: tampoco se descontó el otro producto
    }

    public function test_no_se_anula_dos_veces(): void
    {
        $compra = $this->svc->registrar($this->empresa, $this->datos());
        $this->svc->anular($compra, 'Error');

        $this->assertRechaza('compra', fn () => $this->svc->anular($compra->fresh(), 'Otra vez'));
        $this->assertSame('40', $this->stock('P002'));
    }

    public function test_un_documento_anulado_por_error_se_puede_volver_a_registrar(): void
    {
        $this->svc->anular($this->svc->registrar($this->empresa, $this->datos()), 'Cantidades mal digitadas');

        $nueva = $this->svc->registrar($this->empresa, $this->datos());

        $this->assertSame(EstadoCompra::Pendiente, $nueva->estado);
        $this->assertSame('50', $this->stock('P002'));
    }

    public function test_detalle_de_compra_y_anular_desde_la_pantalla(): void
    {
        $compra = $this->svc->registrar($this->empresa, $this->datos());

        $this->get(CompraResource::getUrl('view', ['record' => $compra]))
            ->assertOk()->assertSee('F001-123')->assertSee('MAYORISTA TEST SAC');
        $this->get('/admin/'.$this->empresa->ruc.'/movimientos')->assertOk()->assertSee('F001-123');

        Livewire::test(ViewCompra::class, ['record' => $compra->getRouteKey()])
            ->callAction('anular', ['motivo' => 'Se registró dos veces']);

        $this->assertSame(EstadoCompra::Anulada, $compra->fresh()->estado);
        $this->assertSame('40', $this->stock('P002'));
    }

    public function test_pantalla_de_nueva_compra(): void
    {
        $lw = Livewire::test(CreateCompra::class)
            ->fillForm([
                'proveedor_id' => $this->proveedor->id,
                'tipo_documento' => '01',
                'serie' => 'F002',
                'numero' => '77',
                'fecha_emision' => '2026-12-01',
                'forma_pago' => 'contado',
                'medio_pago' => 'yape',
            ]);

        $key = array_key_first($lw->get('data.items'));
        $lw->set("data.items.{$key}.producto_id", $this->producto('P002')->id)
            ->set("data.items.{$key}.cantidad", 4)
            ->set("data.items.{$key}.costo_unitario", '20')
            ->call('create')
            ->assertHasNoFormErrors();

        $compra = Compra::sole();
        $this->assertSame('80.00', (string) $compra->total);
        $this->assertSame(EstadoCompra::Pagada, $compra->estado);
        $this->assertSame('44', $this->stock('P002'));
    }

    public function test_solo_el_admin_registra_compras(): void
    {
        $this->entrarComo('contador@demo.pe');
        $this->get('/admin/'.$this->empresa->ruc.'/compras')->assertOk();
        $this->assertFalse(CompraResource::canCreate());
        $this->assertRechaza('permiso', fn () => $this->svc->registrar($this->empresa, $this->datos()));
    }

    public function test_vendedor_no_ve_compras(): void
    {
        $this->svc->registrar($this->empresa, $this->datos());
        $this->entrarComo('vendedor@demo.pe');

        $this->get('/admin/'.$this->empresa->ruc.'/compras')->assertForbidden();
        Livewire::test(ListMovimientos::class)->assertTableColumnHidden('compra.documento');
    }

    private function assertRechaza(string $campo, callable $accion): void
    {
        try {
            $accion();
            $this->fail("Se esperaba un error en \"{$campo}\".");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($campo, $e->errors(), 'Errores: '.json_encode($e->errors()));
        }
    }
}
