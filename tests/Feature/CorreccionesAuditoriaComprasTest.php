<?php

namespace Tests\Feature;

use App\Enums\EstadoCompra;
use App\Filament\Resources\Compras\Pages\CreateCompra;
use App\Filament\Resources\Compras\Pages\ListCompras;
use App\Filament\Resources\Compras\Pages\ViewCompra;
use App\Models\Compra;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\Compras\CompraService;
use App\Services\Facturacion\Gior\GiorException;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Hallazgos de la auditoría de compras: la pantalla entrega números como float y no deben recortarse. */
class CorreccionesAuditoriaComprasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Proveedor $proveedor;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
        $this->proveedor = $this->empresa->proveedores()->create(['tipo_documento' => '6', 'numero_documento' => '20555666777', 'razon_social' => 'DECIMALES SAC']);
        $this->producto = $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();
    }

    private function datos(mixed $cantidad, mixed $costo, string $forma = 'credito', string $numero = '1'): array
    {
        return [
            'proveedor_id' => $this->proveedor->id, 'tipo_documento' => '01', 'serie' => 'F001', 'numero' => $numero,
            'fecha_emision' => now()->toDateString(), 'forma_pago' => $forma,
            'fecha_vencimiento' => $forma === 'credito' ? now()->addMonth()->toDateString() : null,
            'medio_pago' => $forma === 'contado' ? 'efectivo' : null,
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => $cantidad, 'costo_unitario' => $costo, 'tipo_afectacion_igv' => '10']],
        ];
    }

    public function test_una_compra_desde_la_pantalla_conserva_los_decimales(): void
    {
        $antes = (float) $this->producto->stock;
        $undo = Repeater::fake();

        Livewire::test(CreateCompra::class)
            ->fillForm($this->datos(2.5, 33.3))
            ->call('create')
            ->assertHasNoFormErrors();
        $undo();

        $compra = Compra::latest('id')->firstOrFail();
        $this->assertSame('2.5000', (string) $compra->items->first()->cantidad);
        $this->assertSame('83.25', (string) $compra->total);
        $this->assertEqualsWithDelta($antes + 2.5, (float) $this->producto->fresh()->stock, 0.00001);
    }

    public function test_un_pago_desde_la_pantalla_conserva_los_centimos(): void
    {
        $compra = app(CompraService::class)->registrar($this->empresa, $this->datos('1', '150.90'));

        Livewire::test(ViewCompra::class, ['record' => $compra->getRouteKey()])
            ->callAction('pagar', ['fecha' => now()->toDateString(), 'medio' => 'yape', 'monto' => 100.50])
            ->assertHasNoActionErrors();
        $this->assertSame('50.40', (string) $compra->fresh()->saldo);

        app(CompraService::class)->registrarPago($compra->fresh(), ['fecha' => now()->toDateString(), 'medio' => 'yape', 'monto' => 0.5]);
        $this->assertSame('49.90', (string) $compra->fresh()->saldo);
    }

    public function test_el_total_por_pagar_y_la_anulacion_conservan_decimales(): void
    {
        $antes = (float) $this->producto->stock;
        $compra = app(CompraService::class)->registrar($this->empresa, $this->datos(2.5, 60.36));

        Livewire::test(ListCompras::class)->assertSee('S/ 150.90');

        app(CompraService::class)->anular($compra, 'Error');
        $this->assertEqualsWithDelta($antes, (float) $this->producto->fresh()->stock, 0.00001);
    }

    public function test_una_compra_de_total_cero_no_queda_como_deuda(): void
    {
        $compra = app(CompraService::class)->registrar($this->empresa, $this->datos('3', '0'));

        $this->assertSame(EstadoCompra::Pagada, $compra->estado);
        $this->assertSame('0.00', (string) $compra->saldo);
    }

    public function test_un_error_de_gior_con_detalle_anidado_no_revienta(): void
    {
        $e = GiorException::desdeRespuesta(400, ['title' => 'Datos no válidos.', 'errors' => ['username' => ['Es obligatorio.']]], '');

        $this->assertStringContainsString('Es obligatorio.', $e->getMessage());
    }
}
