<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\TipoComprobante;
use App\Filament\Pages\PuntoDeVenta;
use App\Filament\Resources\Comprobantes\Pages\ListComprobantes;
use App\Filament\Resources\Comprobantes\Schemas\ComprobanteForm;
use App\Filament\Resources\Productos\Pages\ManageProductos;
use App\Filament\Resources\Series\Pages\ManageSeries;
use App\Filament\Resources\Sucursales\Pages\ManageSucursales;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Serie;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\Facturacion\CalculadoraTotales;
use App\Services\Facturacion\PayloadBuilder;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SucursalesSeriesTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->actingAs(User::oldest('id')->first());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    private function usar(Serie $serie): void
    {
        $this->empresa->comprobantes()->create([
            'cliente_id' => $this->empresa->clientes()->value('id'),
            'serie_id' => $serie->id,
            'tipo_comprobante' => $serie->tipo_comprobante,
            'serie' => $serie->serie,
            'fecha_emision' => today(),
            'estado' => EstadoComprobante::Borrador,
        ]);
    }

    public function test_toda_serie_cae_en_la_sucursal_principal_si_no_se_elige(): void
    {
        $serie = $this->empresa->series()->create(['tipo_comprobante' => TipoComprobante::Factura, 'serie' => 'F009']);

        $this->assertSame('0000', $serie->sucursal->codigo_establecimiento);
        $this->assertSame($this->empresa->id, $serie->sucursal->empresa_id);
        $this->assertSame(1, $this->empresa->sucursales()->count());
    }

    public function test_crear_sucursal_y_amarrarle_una_serie_desde_el_panel(): void
    {
        Livewire::test(ManageSucursales::class)->callAction('create', [
            'nombre' => 'Taller', 'codigo_establecimiento' => '0001', 'direccion' => 'Av. Taller 123', 'ubigeo' => '040101',
        ])->assertHasNoActionErrors();
        $taller = Sucursal::where('nombre', 'Taller')->firstOrFail();

        Livewire::test(ManageSucursales::class)->callAction('create', [
            'nombre' => 'Otra', 'codigo_establecimiento' => '0001',
        ])->assertHasActionErrors(['codigo_establecimiento' => 'unique']);

        Livewire::test(ManageSeries::class)->callAction('create', [
            'sucursal_id' => $taller->id, 'tipo_comprobante' => '03', 'serie' => 'B002',
        ])->assertHasNoActionErrors();

        $this->assertDatabaseHas('series', ['serie' => 'B002', 'sucursal_id' => $taller->id]);
    }

    public function test_el_comprobante_sale_con_la_direccion_de_la_sucursal_de_su_serie(): void
    {
        $taller = $this->empresa->sucursales()->create([
            'nombre' => 'Taller', 'codigo_establecimiento' => '0001', 'direccion' => 'Av. Taller 123', 'ubigeo' => '040101',
        ]);
        $serie = $this->empresa->series()->create(['tipo_comprobante' => TipoComprobante::Boleta, 'serie' => 'B002', 'sucursal_id' => $taller->id]);
        $this->usar($serie);

        $payload = app(PayloadBuilder::class)->construir($this->empresa->comprobantes()->where('serie_id', $serie->id)->first());

        $this->assertSame('Av. Taller 123', $payload['emisor']['direccion']);
        $this->assertSame('040101', $payload['emisor']['ubigeo']);
    }

    public function test_serie_sin_comprobantes_se_edita_y_se_elimina(): void
    {
        $serie = $this->empresa->series()->create(['tipo_comprobante' => TipoComprobante::Factura, 'serie' => 'F005']);

        Livewire::test(ManageSeries::class)
            ->callAction(TestAction::make('edit')->table($serie), ['serie' => 'F006', 'correlativo' => 130])
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('series', ['id' => $serie->id, 'serie' => 'F006', 'correlativo' => 130]);

        Livewire::test(ManageSeries::class)->callAction(TestAction::make('delete')->table($serie));
        $this->assertDatabaseMissing('series', ['id' => $serie->id]);
    }

    public function test_serie_con_comprobantes_no_se_cambia_ni_se_elimina(): void
    {
        $serie = $this->empresa->series()->where('serie', 'F001')->firstOrFail();
        $this->usar($serie);

        // El formulario ignora los campos bloqueados aunque lleguen en la petición
        Livewire::test(ManageSeries::class)
            ->callAction(TestAction::make('edit')->table($serie), ['serie' => 'F777', 'correlativo' => 0, 'activo' => false])
            ->assertHasNoActionErrors();
        $serie->refresh();
        $this->assertSame('F001', $serie->serie);
        $this->assertFalse($serie->activo);

        Livewire::test(ManageSeries::class)->assertActionHidden(TestAction::make('delete')->table($serie));

        $this->expectException(\LogicException::class);
        $serie->delete();
    }

    public function test_el_modelo_tampoco_deja_renombrar_una_serie_usada(): void
    {
        $serie = $this->empresa->series()->where('serie', 'F001')->firstOrFail();
        $this->usar($serie);

        $this->expectException(\LogicException::class);
        $serie->update(['serie' => 'F777']);
    }

    public function test_sucursal_con_series_no_se_elimina_pero_sin_series_si(): void
    {
        $vacia = $this->empresa->sucursales()->create(['nombre' => 'Vacía', 'codigo_establecimiento' => '0002']);
        Livewire::test(ManageSucursales::class)->callAction(TestAction::make('delete')->table($vacia));
        $this->assertDatabaseMissing('sucursales', ['id' => $vacia->id]);

        $principal = $this->empresa->sucursalPrincipal();
        $this->empresa->series()->firstOrFail()->update(['sucursal_id' => $principal->id]);
        $this->expectException(\LogicException::class);
        $principal->delete();
    }

    public function test_el_producto_guarda_su_nombre(): void
    {
        Livewire::test(ManageProductos::class)->callAction('create', [
            'nombre' => 'Zapatilla urbana', 'descripcion' => 'ZAPATILLA URBANA TALLA 42', 'unidad_medida' => 'NIU',
            'precio_unitario' => 150, 'tipo_afectacion_igv' => '10', 'controla_stock' => false,
        ])->assertHasNoActionErrors();

        $this->assertDatabaseHas('productos', ['nombre' => 'Zapatilla urbana', 'descripcion' => 'ZAPATILLA URBANA TALLA 42']);
    }

    public function test_el_producto_guarda_codigo_de_barras_y_ubicacion(): void
    {
        Livewire::test(ManageProductos::class)->callAction('create', [
            'codigo_barras' => '7751234567890', 'ubicacion' => 'A2-N3-P2', 'descripcion' => 'ZAPATILLA', 'unidad_medida' => 'NIU',
            'precio_unitario' => 150, 'tipo_afectacion_igv' => '10', 'controla_stock' => true, 'stock' => 5,
        ])->assertHasNoActionErrors();

        $this->assertDatabaseHas('productos', ['codigo_barras' => '7751234567890', 'ubicacion' => 'A2-N3-P2']);
    }

    public function test_la_vista_previa_marca_cada_estado_y_solo_el_aceptado_vale(): void
    {
        $serie = $this->empresa->series()->where('serie', 'B001')->firstOrFail();
        $this->usar($serie);
        $c = $this->empresa->comprobantes()->first();
        $this->empresa->update(['pse_proveedor' => 'gior', 'pse_entorno' => 'produccion']);

        Livewire::test(ListComprobantes::class)->assertActionVisible(TestAction::make('vistaPrevia')->table($c));

        $this->get(route('comprobantes.imprimir', $c))->assertOk()->assertSee('BORRADOR · AÚN NO EMITIDO');

        $c->forceFill(['correlativo' => 1, 'estado' => EstadoComprobante::Pendiente])->saveQuietly();
        $this->get(route('comprobantes.imprimir', $c))->assertOk()->assertSee('PENDIENTE DE ENVÍO');

        $c->forceFill(['estado' => EstadoComprobante::Rechazado])->saveQuietly();
        $this->get(route('comprobantes.imprimir', $c))->assertOk()->assertSee('RECHAZADO POR SUNAT');

        $c->forceFill(['estado' => EstadoComprobante::Aceptado, 'simulado' => false])->saveQuietly();
        $this->get(route('comprobantes.imprimir', $c))->assertOk()->assertDontSee('SIN VALOR TRIBUTARIO');
    }

    public function test_la_vista_previa_detalla_el_igv_por_linea_y_en_totales(): void
    {
        $serie = $this->empresa->series()->where('serie', 'B001')->firstOrFail();
        $this->usar($serie);
        $c = $this->empresa->comprobantes()->first();
        $calc = app(CalculadoraTotales::class);
        $c->items()->create([
            'descripcion' => 'ZAPATILLA', 'cantidad' => 1, 'precio_unitario' => 118, 'tipo_afectacion_igv' => '10',
        ] + $calc->calcularItem(1, 118, '10'));

        $this->get(route('comprobantes.imprimir', $c))->assertOk()
            ->assertSee('sin IGV', false)
            ->assertSee('con IGV', false)
            ->assertSee('Gravado - Operación onerosa')
            ->assertSee('100.00')   // valor unitario sin IGV
            ->assertSee('18.00');   // IGV de la línea
    }

    public function test_la_impresion_muestra_la_direccion_de_la_sucursal_de_la_serie(): void
    {
        $this->empresa->update(['direccion' => 'Av. Fiscal 1']);
        $taller = $this->empresa->sucursales()->create(['nombre' => 'Taller', 'codigo_establecimiento' => '0001', 'direccion' => 'Av. Taller 123']);
        $serie = $this->empresa->series()->create(['tipo_comprobante' => TipoComprobante::Boleta, 'serie' => 'B002', 'sucursal_id' => $taller->id]);
        $this->usar($serie);
        $c = $this->empresa->comprobantes()->where('serie_id', $serie->id)->first();

        $this->get(route('comprobantes.imprimir', $c))->assertSee('Av. Taller 123')->assertDontSee('Av. Fiscal 1');
    }

    public function test_la_sucursal_principal_copia_la_direccion_fiscal_de_la_empresa(): void
    {
        $principal = $this->empresa->sucursalPrincipal();

        $this->empresa->update(['direccion' => 'Calle Nueva 456', 'distrito' => 'Cerro Colorado']);

        $this->assertSame('Calle Nueva 456', $principal->refresh()->direccion);
        $this->assertSame('Cerro Colorado', $principal->distrito);
    }

    public function test_el_punto_de_venta_emite_desde_la_serie_de_la_sucursal_elegida(): void
    {
        $taller = $this->empresa->sucursales()->create(['nombre' => 'Taller', 'codigo_establecimiento' => '0001', 'direccion' => 'Av. Taller 123']);
        $this->empresa->series()->create(['tipo_comprobante' => TipoComprobante::Boleta, 'serie' => 'B002', 'sucursal_id' => $taller->id]);
        $servicio = $this->empresa->productos()->where('codigo', 'S001')->firstOrFail();

        $pos = Livewire::test(PuntoDeVenta::class);
        $this->assertCount(2, $pos->instance()->sucursales(), 'Con dos sucursales el POS pregunta cuál');

        $pos->set('sucursalId', $taller->id)->call('agregar', $servicio->id)->call('cobrar')->assertSee('Venta registrada');

        $this->assertSame('B002', Comprobante::sole()->serie);
        $this->assertSame($taller->id, session('pos.sucursal.'.auth()->id().'.'.$this->empresa->id), 'La elección se recuerda');
    }

    public function test_el_selector_de_series_indica_la_sucursal_solo_si_hay_varias(): void
    {
        $this->assertSame('B001', ComprobanteForm::series(TipoComprobante::Boleta)[$this->empresa->series()->where('serie', 'B001')->value('id')]);

        $taller = $this->empresa->sucursales()->create(['nombre' => 'Taller', 'codigo_establecimiento' => '0001']);
        $serie = $this->empresa->series()->create(['tipo_comprobante' => TipoComprobante::Boleta, 'serie' => 'B002', 'sucursal_id' => $taller->id]);

        $this->assertSame('B002 · Taller', ComprobanteForm::series(TipoComprobante::Boleta)[$serie->id]);
    }
}
