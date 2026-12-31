<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoCotizacion;
use App\Enums\EstadoPedido;
use App\Enums\TipoComprobante;
use App\Enums\TipoDocumentoIdentidad;
use App\Enums\TipoMovimientoStock;
use App\Exceptions\PedidoInmutable;
use App\Filament\Pages\PuntoDeVenta;
use App\Filament\Resources\Cotizaciones\CotizacionResource;
use App\Filament\Resources\Cotizaciones\Pages\ViewCotizacion;
use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Filament\Resources\Productos\Pages\ManageProductos;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\Empresa;
use App\Models\MovimientoStock;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use App\Services\Cotizaciones\CotizacionService;
use App\Services\Facturacion\EmisionService;
use App\Services\Inventario\StockService;
use App\Services\Pedidos\PedidoService;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PedidoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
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

    private function configurar(bool $reserva, bool $bloquea = true): void
    {
        $this->empresa->update(['reservar_stock_pedidos' => $reserva, 'bloquear_venta_sin_stock' => $bloquea]);
    }

    /** P002: 40 units in stock. */
    private function producto(): Producto
    {
        return $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();
    }

    private function linea(int $cantidad): array
    {
        $p = $this->producto();

        return [
            'producto_id' => $p->id, 'codigo' => $p->codigo, 'descripcion' => $p->descripcion,
            'unidad_medida' => $p->unidad_medida, 'tipo_afectacion_igv' => $p->tipo_afectacion_igv,
            'cantidad' => $cantidad, 'precio_unitario' => $p->precioConIgv(),
        ];
    }

    /** An identified client: receipts above S/ 700 require one. */
    private function cliente(): int
    {
        return $this->empresa->clientes()->where('tipo_documento', '!=', TipoDocumentoIdentidad::SinDocumento)->firstOrFail()->id;
    }

    private function pedir(int $cantidad): Pedido
    {
        return app(PedidoService::class)->crear(
            $this->empresa->fresh(), ['cliente_id' => $this->cliente()], [$this->linea($cantidad)],
        );
    }

    private function convertir(Pedido $pedido): Comprobante
    {
        $serie = $this->empresa->series()->where('tipo_comprobante', TipoComprobante::Boleta)->where('activo', true)->firstOrFail();

        return app(PedidoService::class)->convertir($pedido, TipoComprobante::Boleta, $serie->id);
    }

    private function emitir(Comprobante $c): Comprobante
    {
        return app(EmisionService::class)->emitir($c);
    }

    private function salida(int $cantidad): void
    {
        app(StockService::class)->registrarManual($this->producto(), TipoMovimientoStock::Salida, $cantidad);
    }

    private function assertFalta(callable $accion, string $mensaje): void
    {
        try {
            $accion();
            $this->fail('Expected a stock error');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($mensaje, collect($e->errors())->flatten()->implode(' '));
        }
    }

    public function test_el_menu_separa_preventa_de_ventas(): void
    {
        $this->assertSame('Preventa', PedidoResource::getNavigationGroup());
        $this->assertSame('Preventa', CotizacionResource::getNavigationGroup());
        $this->get(PedidoResource::getUrl('index'))->assertOk()->assertSeeInOrder(['Preventa', 'Ventas']);
    }

    public function test_crear_un_pedido_desde_la_pantalla(): void
    {
        Livewire::test(CreatePedido::class)
            ->fillForm(['cliente_id' => $this->cliente(), 'items' => [$this->linea(3)]])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('3.0000', Pedido::sole()->items->sole()->cantidad);
    }

    public function test_las_pantallas_ofrecen_las_acciones(): void
    {
        $pedido = $this->pedir(1);
        Livewire::test(ListPedidos::class)->assertCanSeeTableRecords([$pedido]);
        Livewire::test(ViewPedido::class, ['record' => $pedido->id])
            ->assertActionVisible('convertir')
            ->callAction('anular');
        $this->assertSame(EstadoPedido::Anulado, $pedido->fresh()->situacion());

        $cotizacion = app(CotizacionService::class)->crear($this->empresa, ['cliente_id' => $this->cliente()], [$this->linea(1)]);
        Livewire::test(ViewCotizacion::class, ['record' => $cotizacion->id])->callAction('generarPedido');
        $this->assertSame($cotizacion->id, Pedido::query()->latest('id')->first()->cotizacion_id);
    }

    public function test_la_pantalla_convierte_el_pedido_en_borrador(): void
    {
        $pedido = $this->pedir(1);
        $serie = $this->empresa->series()->where('tipo_comprobante', TipoComprobante::Boleta)->where('activo', true)->firstOrFail();

        foreach ([ViewPedido::class => ['record' => $pedido->id], ListPedidos::class => []] as $pagina => $parametros) {
            $datos = ['tipo_comprobante' => TipoComprobante::Boleta->value, 'serie_id' => $serie->id];
            $componente = Livewire::test($pagina, $parametros);
            $pagina === ViewPedido::class
                ? $componente->callAction('convertir', $datos)
                : $componente->callTableAction('convertir', $pedido, $datos);

            $this->assertNotNull($pedido->fresh()->comprobante_id, "No draft from {$pagina}");
            $pedido->fresh()->comprobante->delete();
        }
    }

    public function test_un_rechazado_no_se_puede_vender_dos_veces(): void
    {
        $this->configurar(reserva: true);
        $pedido = $this->pedir(10);
        $rechazado = $this->rechazar($this->emitir($this->convertir($pedido)));

        $this->assertFalta(fn () => $this->convertir($pedido->fresh()), 'ya no se puede convertir');

        // Deleting the corrected draft and correcting again keeps the order attached
        app(EmisionService::class)->duplicar($rechazado)->delete();
        $this->assertSame($rechazado->id, $pedido->fresh()->comprobante_id);
        $this->emitir(app(EmisionService::class)->duplicar($rechazado->fresh()));

        $this->assertSame(EstadoPedido::Atendido, $pedido->fresh()->situacion());
        $this->assertSame(30.0, (float) $this->producto()->stock);
        $this->salida(30);
    }

    public function test_un_pedido_rechazado_se_puede_anular(): void
    {
        $pedido = $this->pedir(1);
        $this->rechazar($this->emitir($this->convertir($pedido)));

        app(PedidoService::class)->anular($pedido->fresh());

        $this->assertSame(EstadoPedido::Anulado, $pedido->fresh()->situacion());
    }

    public function test_un_producto_pedido_tiene_historial(): void
    {
        $producto = $this->empresa->productos()->create([
            'codigo' => 'N001', 'descripcion' => 'Nuevo', 'unidad_medida' => $this->producto()->unidad_medida,
            'precio_unitario' => 10, 'tipo_afectacion_igv' => $this->producto()->tipo_afectacion_igv,
        ]);
        $this->assertFalse($producto->tieneHistorial());

        app(PedidoService::class)->crear($this->empresa, ['cliente_id' => $this->cliente()], [[
            'producto_id' => $producto->id, 'descripcion' => 'Nuevo', 'cantidad' => 1, 'precio_unitario' => $producto->precioConIgv(),
        ]]);

        $this->assertTrue($producto->tieneHistorial());
    }

    private function rechazar(Comprobante $c): Comprobante
    {
        Comprobante::sinProteccion(fn () => $c->update(['estado' => EstadoComprobante::Rechazado]));

        return $c->fresh();
    }

    public function test_el_punto_de_venta_y_productos_muestran_lo_disponible(): void
    {
        $this->configurar(reserva: true);
        $this->pedir(30);
        $producto = $this->producto();

        Livewire::test(PuntoDeVenta::class)
            ->set('busqueda', $producto->codigo)
            ->assertSee('Quedan 10')
            ->call('agregar', $producto->id)
            ->assertSet("carrito.p{$producto->id}.stock", 10.0);
        Livewire::test(ManageProductos::class)->assertSee('30 reservado');
    }

    public function test_reservar_no_mueve_stock_ni_kardex(): void
    {
        $this->configurar(reserva: true);
        $movimientos = MovimientoStock::count();

        $pedido = $this->pedir(30);

        $this->assertSame('PED-000001', $pedido->codigo);
        $this->assertTrue($pedido->reserva_stock);
        $this->assertSame(40.0, (float) $this->producto()->stock);
        $this->assertSame($movimientos, MovimientoStock::count());
    }

    public function test_lo_reservado_no_se_puede_pedir_ni_sacar(): void
    {
        $this->configurar(reserva: true);
        $this->pedir(30);

        $this->assertFalta(fn () => $this->pedir(11), 'quedan 10');
        $this->assertFalta(fn () => $this->salida(11), 'quedan 10');
        $this->assertSame(1, Pedido::count());
        $this->salida(10);
        $this->assertSame(30.0, (float) $this->producto()->stock);
    }

    public function test_sin_la_opcion_el_pedido_no_aparta_nada(): void
    {
        $this->configurar(reserva: false);

        $this->pedir(30);
        $this->pedir(30);
        $this->salida(40);

        $this->assertSame(0.0, (float) $this->producto()->stock);
    }

    public function test_vendiendo_sin_stock_permitido_la_reserva_no_bloquea(): void
    {
        $this->configurar(reserva: true, bloquea: false);

        $this->pedir(30);
        $this->pedir(30);
        $this->salida(40);

        $this->assertSame(0.0, (float) $this->producto()->stock);
    }

    public function test_el_borrador_mantiene_la_reserva_y_emitir_la_vuelve_salida(): void
    {
        $this->configurar(reserva: true);
        $pedido = $this->pedir(30);
        $borrador = $this->convertir($pedido);

        $this->assertSame(EstadoPedido::Pendiente, $pedido->fresh()->situacion());
        $this->assertFalta(fn () => $this->salida(11), 'quedan 10');

        // Its own reservation does not stop it
        $this->emitir($borrador);

        $this->assertSame(EstadoPedido::Atendido, $pedido->fresh()->situacion());
        $this->assertSame(10.0, (float) $this->producto()->stock);
        $this->salida(10);
    }

    public function test_un_pedido_no_puede_emitirse_sobre_lo_reservado_por_otro(): void
    {
        $this->configurar(reserva: false);
        $sinReserva = $this->pedir(15);
        $this->configurar(reserva: true);
        $this->pedir(30);

        $this->assertFalta(fn () => $this->emitir($this->convertir($sinReserva)), 'quedan 10');
        $this->assertSame(40.0, (float) $this->producto()->stock);
    }

    public function test_anular_libera_la_reserva(): void
    {
        $this->configurar(reserva: true);
        $pedido = $this->pedir(30);

        app(PedidoService::class)->anular($pedido);

        $this->assertSame(EstadoPedido::Anulado, $pedido->fresh()->situacion());
        $this->salida(40);
    }

    public function test_un_pedido_con_borrador_no_se_anula_hasta_eliminarlo(): void
    {
        $pedido = $this->pedir(1);
        $borrador = $this->convertir($pedido);

        $this->assertFalta(fn () => app(PedidoService::class)->anular($pedido), 'elimínalo');
        $borrador->delete();
        app(PedidoService::class)->anular($pedido->fresh());
        $this->assertSame(EstadoPedido::Anulado, $pedido->fresh()->situacion());
    }

    public function test_un_pedido_no_se_modifica_ni_se_elimina(): void
    {
        $pedido = $this->pedir(1);

        $this->expectException(PedidoInmutable::class);
        $pedido->update(['total' => 1]);
    }

    public function test_desde_una_cotizacion_copia_los_precios_y_la_cierra(): void
    {
        $cotizacion = app(CotizacionService::class)->crear(
            $this->empresa, ['cliente_id' => $this->empresa->clientes()->firstOrFail()->id], [$this->linea(2)],
        );
        $this->producto()->update(['precio_unitario' => 500]);

        $pedido = app(PedidoService::class)->desdeCotizacion($cotizacion);

        $this->assertSame((string) $cotizacion->total, (string) $pedido->total);
        $cotizacion = Cotizacion::findOrFail($cotizacion->id);
        $this->assertSame(EstadoCotizacion::Convertida, $cotizacion->situacion());
        $this->assertSame('Pedido PED-000001', $cotizacion->convertidaEn());
        $this->assertFalta(fn () => app(PedidoService::class)->desdeCotizacion($cotizacion), 'ya no se puede');

        // Voiding the order gives the quote back
        app(PedidoService::class)->anular($pedido);
        $this->assertTrue(Cotizacion::findOrFail($cotizacion->id)->convertible());
    }

    public function test_un_vendedor_puede_facturar_un_pedido_al_precio_pactado(): void
    {
        $this->como(User::where('email', 'vendedor@demo.pe')->firstOrFail());
        $pedido = $this->pedir(2);
        Producto::query()->whereKey($this->producto()->id)->update(['precio_unitario' => 500]);

        $emitido = $this->emitir($this->convertir($pedido));

        $this->assertSame((string) $pedido->total, (string) $emitido->total);
    }

    public function test_la_copia_de_un_comprobante_rechazado_hereda_el_pedido(): void
    {
        $this->configurar(reserva: true);
        $pedido = $this->pedir(30);
        $emitido = $this->emitir($this->convertir($pedido));
        Comprobante::sinProteccion(fn () => $emitido->update(['estado' => EstadoComprobante::Rechazado]));

        $this->assertSame(EstadoPedido::Pendiente, $pedido->fresh()->situacion());
        $copia = app(EmisionService::class)->duplicar($emitido->fresh());

        $this->assertSame($copia->id, $pedido->fresh()->comprobante_id);
        $this->assertFalta(fn () => $this->salida(11), 'quedan 10');
    }
}
