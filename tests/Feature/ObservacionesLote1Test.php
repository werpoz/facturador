<?php

namespace Tests\Feature;

use App\Enums\TipoMovimientoStock;
use App\Filament\Resources\Comprobantes\Pages\CreateComprobante;
use App\Filament\Resources\Comprobantes\Pages\EditComprobante;
use App\Filament\Resources\Comprobantes\Pages\ViewComprobante;
use App\Filament\Resources\GuiasRemision\GuiaRemisionResource;
use App\Filament\Resources\Movimientos\MovimientoResource;
use App\Filament\Resources\Movimientos\Pages\ListMovimientos;
use App\Filament\Resources\Productos\Pages\ManageProductos;
use App\Filament\Resources\Series\Pages\ManageSeries;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ObservacionesLote1Test extends TestCase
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

    private function producto(string $codigo): Producto
    {
        return $this->empresa->productos()->where('codigo', $codigo)->firstOrFail();
    }

    private function formulario(int $cantidad = 2)
    {
        $lw = Livewire::test(CreateComprobante::class)
            ->fillForm(['tipo_comprobante' => '01'])
            ->fillForm(['cliente_id' => $this->empresa->clientes()->where('numero_documento', '20100070970')->value('id')]);

        $key = array_key_first($lw->get('data.items'));

        return $lw->set("data.items.{$key}.producto_id", $this->producto('P002')->id)
            ->set("data.items.{$key}.cantidad", $cantidad);
    }

    // FACT-001
    public function test_detail_shows_unit_value_without_igv_next_to_unit_price_with_igv(): void
    {
        $this->formulario()->call('guardarYEmitir');
        $item = Comprobante::latest('id')->first()->items()->first();

        Livewire::test(ViewComprobante::class, ['record' => $item->comprobante_id])
            ->assertSee('V. unit. (sin IGV)')
            ->assertSee('P. unit. (con IGV)')
            ->assertSee(number_format((float) $item->valor_unitario, 2))
            ->assertSee(number_format((float) $item->precio_unitario, 2));
    }

    // SER-001
    public function test_used_series_explains_why_it_cannot_be_deleted(): void
    {
        $this->formulario()->call('guardarYEmitir');
        $used = $this->empresa->series()->where('serie', 'F001')->firstOrFail();
        $unused = $this->empresa->series()->where('serie', 'B001')->firstOrFail();

        Livewire::test(ManageSeries::class)
            ->assertActionHidden(TestAction::make('delete')->table($used))
            ->assertActionVisible(TestAction::make('noEliminable')->table($used))
            ->assertActionHidden(TestAction::make('noEliminable')->table($unused))
            ->assertActionVisible(TestAction::make('delete')->table($unused))
            ->mountAction(TestAction::make('noEliminable')->table($used))
            ->assertMountedActionModalSee('No se puede eliminar la serie F001')
            ->assertMountedActionModalSee('1 documento emitido');

        $this->assertModelExists($used);
    }

    // VEN-003
    public function test_new_document_can_be_previewed_without_saving_it(): void
    {
        $before = Comprobante::count();
        $stock = $this->producto('P002')->stock;

        $this->formulario()
            ->mountAction('vistaPrevia')
            ->assertMountedActionModalSee('BORRADOR · AÚN NO EMITIDO')
            ->assertMountedActionModalSee($this->producto('P002')->descripcion)
            ->assertMountedActionModalSee('141.36');

        $this->assertSame($before, Comprobante::count());
        $this->assertSame($stock, $this->producto('P002')->stock);
    }

    public function test_draft_being_edited_previews_the_values_on_screen(): void
    {
        $this->formulario()->call('create');
        $draft = Comprobante::latest('id')->first();
        $lw = Livewire::test(EditComprobante::class, ['record' => $draft->getRouteKey()]);
        $key = array_key_first($lw->get('data.items'));

        $lw->set("data.items.{$key}.cantidad", 3)
            ->mountAction('vistaPrevia')
            ->assertMountedActionModalSee('212.05');

        $this->assertSame('141.36', $draft->refresh()->total);
    }

    public function test_preview_of_an_incomplete_form_reports_the_missing_fields(): void
    {
        Livewire::test(CreateComprobante::class)
            ->fillForm(['cliente_id' => null])
            ->mountAction('vistaPrevia')
            ->assertHasFormErrors(['cliente_id' => 'required']);
    }

    // VEN-001
    public function test_dispatch_guides_and_kardex_live_in_the_inventory_menu(): void
    {
        $this->assertSame('Inventario', GuiaRemisionResource::getNavigationGroup());
        $this->assertSame('Inventario', MovimientoResource::getNavigationGroup());
    }

    // INV-001
    public function test_goods_leave_the_warehouse_without_a_sales_document(): void
    {
        $before = Comprobante::count();

        Livewire::test(ManageProductos::class)
            ->callTableAction('stock', $this->producto('P002'), ['tipo' => 'salida', 'cantidad' => 5, 'motivo' => 'Entrega en obra'])
            ->assertHasNoTableActionErrors();

        $movement = MovimientoStock::latest('id')->first();
        $this->assertSame(
            [TipoMovimientoStock::Salida, '-5.0000', 'Entrega en obra'],
            [$movement->tipo, $movement->cantidad, $movement->motivo],
        );
        $this->assertSame(35.0, (float) $this->producto('P002')->stock);
        $this->assertSame($before, Comprobante::count());
    }

    public function test_exit_is_registered_from_the_kardex_and_needs_a_reason(): void
    {
        $id = $this->producto('P002')->id;

        Livewire::test(ListMovimientos::class)
            ->callAction('salida', ['producto_id' => $id, 'cantidad' => 2])
            ->assertHasActionErrors(['motivo' => 'required']);

        Livewire::test(ListMovimientos::class)
            ->callAction('salida', ['producto_id' => $id, 'cantidad' => 2, 'motivo' => 'Muestra para cliente'])
            ->assertHasNoActionErrors();

        $this->assertSame(38.0, (float) $this->producto('P002')->stock);
    }

    public function test_exit_cannot_exceed_stock_when_the_company_blocks_it(): void
    {
        $this->empresa->update(['bloquear_venta_sin_stock' => true]);

        Livewire::test(ListMovimientos::class)
            ->callAction('salida', ['producto_id' => $this->producto('P002')->id, 'cantidad' => 41, 'motivo' => 'Entrega']);

        $this->assertSame(40.0, (float) $this->producto('P002')->stock);
        $this->assertFalse(MovimientoStock::where('tipo', 'salida')->exists());
    }
}
