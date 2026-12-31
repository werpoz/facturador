<?php

namespace Tests\Feature;

use App\Enums\TipoComprobante;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\Comprobantes\Pages\CreateComprobante;
use App\Filament\Resources\Comprobantes\Pages\ListComprobantes;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Credit and debit notes start from an issued document, never from "Nuevo comprobante". */
class NotasDesdeListadoTest extends TestCase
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

    private function invoice(): Comprobante
    {
        $lw = Livewire::test(CreateComprobante::class)
            ->fillForm(['tipo_comprobante' => '01'])
            ->fillForm(['cliente_id' => $this->empresa->clientes()->where('numero_documento', '20100070970')->value('id')]);
        $key = array_key_first($lw->get('data.items'));
        $lw->set("data.items.{$key}.producto_id", $this->empresa->productos()->where('codigo', 'P002')->value('id'))
            ->call('guardarYEmitir');

        return Comprobante::latest('id')->first();
    }

    private function serie(string $code): int
    {
        return $this->empresa->series()->where('serie', $code)->value('id');
    }

    /** @return array<int, string> */
    private function offeredTypes($lw): array
    {
        $field = $lw->instance()->form->getComponent(fn ($c) => method_exists($c, 'getName') && $c->getName() === 'tipo_comprobante');

        return array_map('strval', array_keys($field->getOptions()));
    }

    public function test_new_document_only_offers_invoice_and_receipt(): void
    {
        $this->assertSame(['01', '03'], $this->offeredTypes(Livewire::test(CreateComprobante::class)));
    }

    public function test_a_note_type_in_the_url_does_not_open_a_note(): void
    {
        Livewire::withQueryParams(['tipo' => '07'])->test(CreateComprobante::class)
            ->assertSet('data.tipo_comprobante', TipoComprobante::Boleta->value);
    }

    public function test_the_list_offers_both_notes_for_an_issued_document(): void
    {
        $invoice = $this->invoice();

        Livewire::test(ListComprobantes::class)
            ->assertActionHasUrl(TestAction::make('nota_credito')->table($invoice),
                ComprobanteResource::getUrl('create', ['tipo' => '07', 'referencia' => $invoice->id]))
            ->assertActionHasUrl(TestAction::make('nota_debito')->table($invoice),
                ComprobanteResource::getUrl('create', ['tipo' => '08', 'referencia' => $invoice->id]));
    }

    public function test_debit_note_opens_preloaded_with_the_matching_series(): void
    {
        $invoice = $this->invoice();

        $lw = Livewire::withQueryParams(['tipo' => '08', 'referencia' => $invoice->id])->test(CreateComprobante::class)
            ->assertSet('data.tipo_comprobante', TipoComprobante::NotaDebito->value)
            ->assertSet('data.comprobante_referencia_id', $invoice->id)
            ->assertSet('data.serie_id', $this->serie('FD01'));

        $this->assertSame(['07', '08'], $this->offeredTypes($lw));
    }

    public function test_switching_between_notes_keeps_the_referenced_document(): void
    {
        $invoice = $this->invoice();

        Livewire::withQueryParams(['referencia' => $invoice->id])->test(CreateComprobante::class)
            ->assertSet('data.serie_id', $this->serie('FC01'))
            ->fillForm(['tipo_comprobante' => '08'])
            ->assertSet('data.comprobante_referencia_id', $invoice->id)
            ->assertSet('data.serie_id', $this->serie('FD01'))
            ->assertSet('data.motivo_codigo', null);
    }
}
