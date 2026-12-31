<?php

namespace Tests\Feature;

use App\Enums\AlExceder;
use App\Enums\EstadoComprobante;
use App\Enums\RolEmpresa;
use App\Enums\TipoComprobante;
use App\Filament\Resources\Comprobantes\Pages\CreateComprobante;
use App\Filament\Resources\Comprobantes\Pages\EditComprobante;
use App\Filament\Resources\Movimientos\Pages\ListMovimientos;
use App\Filament\Resources\Productos\Pages\ManageProductos;
use App\Filament\Resources\Series\Pages\ManageSeries;
use App\Filament\Widgets\UltimosComprobantes;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Membresia;
use App\Models\Producto;
use App\Models\Suscripcion;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class ObservacionesBloque1Test extends TestCase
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

    private function product(): Producto
    {
        return $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();
    }

    private function form(string $type = '01')
    {
        $lw = Livewire::test(CreateComprobante::class)
            ->fillForm(['tipo_comprobante' => $type])
            ->fillForm(['cliente_id' => $this->empresa->clientes()->where('numero_documento', '20100070970')->value('id')]);
        $key = array_key_first($lw->get('data.items'));

        return $lw->set("data.items.{$key}.producto_id", $this->product()->id);
    }

    private function invoice(): Comprobante
    {
        $this->form()->call('guardarYEmitir');

        return Comprobante::latest('id')->first();
    }

    private function creditNote(Comprobante $invoice)
    {
        return Livewire::withQueryParams(['referencia' => $invoice->id])->test(CreateComprobante::class)
            ->fillForm(['motivo_codigo' => '06', 'motivo_descripcion' => 'Full return']);
    }

    public function test_note_can_be_saved_for_a_document_older_than_the_200_most_recent(): void
    {
        $invoice = $this->invoice();
        DB::table('comprobantes')->where('id', $invoice->id)->update(['fecha_emision' => today()->subDay()]);

        $row = (array) DB::table('comprobantes')->where('id', $invoice->id)->first();
        unset($row['id']);
        DB::table('comprobantes')->insert(array_map(
            fn (int $i) => ['correlativo' => 1000 + $i, 'fecha_emision' => today(), 'clave_venta' => null] + $row,
            range(1, 200),
        ));

        $this->creditNote($invoice)->call('guardarYEmitir')->assertHasNoFormErrors();

        $this->assertSame($invoice->id, Comprobante::latest('id')->first()->comprobante_referencia_id);
    }

    public function test_reference_search_finds_by_number_and_customer(): void
    {
        $invoice = $this->invoice();
        $field = Livewire::withQueryParams(['referencia' => $invoice->id])->test(CreateComprobante::class)
            ->instance()->form->getComponent(fn ($c) => method_exists($c, 'getName') && $c->getName() === 'comprobante_referencia_id');

        $this->assertArrayHasKey($invoice->id, $field->getSearchResults($invoice->numero));
        $this->assertArrayHasKey($invoice->id, $field->getSearchResults($invoice->cliente->numero_documento));
        $this->assertSame([], $field->getSearchResults('F999-1'));
    }

    public function test_note_cannot_point_to_a_document_that_was_not_accepted(): void
    {
        $this->form()->call('create');
        $draft = Comprobante::latest('id')->first();
        $invoice = $this->invoice();

        $this->creditNote($invoice)
            ->set('data.comprobante_referencia_id', $draft->id)
            ->call('create')
            ->assertHasFormErrors(['comprobante_referencia_id']);
    }

    public function test_note_accepts_a_product_deactivated_after_the_sale(): void
    {
        $invoice = $this->invoice();
        $this->product()->update(['activo' => false]);

        $this->creditNote($invoice)->call('guardarYEmitir')->assertHasNoFormErrors();

        $note = Comprobante::latest('id')->first();
        $this->assertSame([TipoComprobante::NotaCredito, EstadoComprobante::Aceptado], [$note->tipo_comprobante, $note->estado]);
    }

    public function test_new_sale_still_rejects_a_deactivated_product(): void
    {
        $lw = $this->form();
        $this->product()->update(['activo' => false]);
        $key = array_key_first($lw->get('data.items'));

        $lw->call('create')->assertHasFormErrors(["items.{$key}.producto_id"]);
    }

    public function test_debit_note_starts_with_an_empty_detail(): void
    {
        $invoice = $this->invoice();

        $lw = Livewire::withQueryParams(['tipo' => '08', 'referencia' => $invoice->id])->test(CreateComprobante::class);

        $items = array_values($lw->get('data.items'));
        $this->assertCount(1, $items);
        $this->assertNull($items[0]['producto_id']);
        $this->assertEmpty($items[0]['precio_unitario']);
    }

    public function test_switching_note_type_swaps_the_detail(): void
    {
        $invoice = $this->invoice();
        $lw = Livewire::withQueryParams(['referencia' => $invoice->id])->test(CreateComprobante::class)
            ->fillForm(['tipo_comprobante' => '08']);
        $this->assertNull(array_values($lw->get('data.items'))[0]['producto_id']);

        $lw->fillForm(['tipo_comprobante' => '07']);
        $this->assertSame($this->product()->id, (int) array_values($lw->get('data.items'))[0]['producto_id']);
    }

    public function test_exit_above_stock_explains_why_in_the_quantity_field(): void
    {
        $this->empresa->update(['bloquear_venta_sin_stock' => true]);
        $exit = ['cantidad' => 41, 'motivo' => 'Delivery'];

        Livewire::test(ListMovimientos::class)
            ->callAction('salida', ['producto_id' => $this->product()->id] + $exit)
            ->assertHasActionErrors(['cantidad']);

        Livewire::test(ManageProductos::class)
            ->callTableAction('stock', $this->product(), ['tipo' => 'salida'] + $exit)
            ->assertHasTableActionErrors(['cantidad']);

        $this->assertSame(40.0, (float) $this->product()->stock);
    }

    public function test_seller_preview_shows_the_total_that_will_be_issued(): void
    {
        $this->form('03')->call('create');
        $draft = Comprobante::latest('id')->first();
        $this->product()->update(['precio_unitario' => '100']);

        $seller = User::factory()->create();
        Membresia::create(['empresa_id' => $this->empresa->id, 'user_id' => $seller->id, 'rol' => RolEmpresa::Vendedor]);
        $this->actingAs($seller);

        Livewire::test(EditComprobante::class, ['record' => $draft->getRouteKey()])
            ->mountAction('vistaPrevia')
            ->assertMountedActionModalSee('118.00');
    }

    public function test_series_with_only_drafts_asks_to_delete_them_first(): void
    {
        $this->form()->call('create');
        $series = $this->empresa->series()->where('serie', 'F001')->firstOrFail();

        Livewire::test(ManageSeries::class)
            ->mountAction(TestAction::make('noEliminable')->table($series))
            ->assertMountedActionModalSee('1 borrador sin emitir')
            ->assertMountedActionModalDontSee('SUNAT');
    }

    public function test_read_only_dashboard_does_not_offer_a_new_document(): void
    {
        Livewire::test(UltimosComprobantes::class)->assertTableActionVisible('nuevo');

        Suscripcion::create([
            'empresa_id' => $this->empresa->id, 'limite_documentos' => 1, 'al_exceder' => AlExceder::Bloquear,
            'inicio' => today()->subMonth(), 'vence' => today()->subDay(),
        ]);
        Filament::bootCurrentPanel();
        app()->forgetScopedInstances();

        Livewire::test(UltimosComprobantes::class)->assertTableActionHidden('nuevo');
    }
}
