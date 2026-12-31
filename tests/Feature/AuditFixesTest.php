<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\MotivoNotaCredito;
use App\Enums\TipoComprobante;
use App\Filament\Widgets\VentasChart;
use App\Filament\Widgets\VentasOverview;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Facturacion\EmisionService;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->signIn('admin@demo.pe');
    }

    private function signIn(string $email): void
    {
        $this->actingAs(User::where('email', $email)->firstOrFail());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    private function document(array $attributes, string $serie): Comprobante
    {
        $c = $this->empresa->comprobantes()->create($attributes + [
            'cliente_id' => $this->empresa->clientes()->where('numero_documento', '20100070970')->value('id'),
            'serie_id' => $this->empresa->series()->where('serie', $serie)->value('id'),
            'serie' => $serie, 'fecha_emision' => today(), 'estado' => EstadoComprobante::Borrador,
        ]);
        $c->items()->create([
            'descripcion' => 'Servicio', 'cantidad' => 1, 'precio_unitario' => '118', 'tipo_afectacion_igv' => '10',
            'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
        ]);

        return $c;
    }

    /** These two reasons do not reduce what the client owes, but every accepted credit note does. */
    public function test_credit_note_reasons_that_would_wipe_the_sale_are_refused(): void
    {
        $invoice = app(EmisionService::class)->emitir($this->document(['tipo_comprobante' => TipoComprobante::Factura], 'F001'));
        $this->assertArrayNotHasKey('03', MotivoNotaCredito::disponibles());
        $this->assertArrayNotHasKey('13', MotivoNotaCredito::disponibles());

        foreach (['03', '13'] as $reason) {
            $note = $this->document([
                'tipo_comprobante' => TipoComprobante::NotaCredito, 'comprobante_referencia_id' => $invoice->id,
                'motivo_codigo' => $reason, 'motivo_descripcion' => 'Ajuste',
            ], 'FC01');

            try {
                app(EmisionService::class)->emitir($note);
                $this->fail("Reason {$reason} was accepted.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('motivo_codigo', $e->errors());
            }
        }

        $this->assertSame('118.00', $invoice->venta->fresh()->neto);
    }

    public function test_the_seller_does_not_see_the_business_totals(): void
    {
        $this->signIn('vendedor@demo.pe');
        $this->assertFalse(VentasChart::canView());
        Livewire::test(VentasOverview::class)
            ->assertSee('Por atender')
            ->assertDontSee('Ventas del mes')
            ->assertDontSee('Ventas de hoy');

        foreach (['admin@demo.pe', 'contador@demo.pe'] as $email) {
            $this->signIn($email);
            $this->assertTrue(VentasChart::canView());
            Livewire::test(VentasOverview::class)->assertSee('Ventas del mes');
        }
    }
}
