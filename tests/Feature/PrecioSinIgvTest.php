<?php

namespace Tests\Feature;

use App\Filament\Pages\PuntoDeVenta;
use App\Filament\Resources\Productos\Pages\ManageProductos;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** El precio del catálogo va SIN IGV: el IGV se suma al vender según la afectación del producto. */
class PrecioSinIgvTest extends TestCase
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

    public function test_el_precio_con_igv_sale_del_precio_base_y_la_afectacion(): void
    {
        $this->assertSame('2948.8200', $this->producto('P001')->precioConIgv(), 'Gravado: 2499.00 + 18%');
        $this->assertSame('45.0000', $this->producto('L001')->precioConIgv(), 'Exonerado: no paga IGV');
        $this->assertSame('2499.0000000000', $this->producto('P001')->precio_unitario, 'El catálogo conserva el precio base');
    }

    public function test_la_venta_cobra_el_precio_base_mas_igv(): void
    {
        // Una boleta de más de S/ 700 exige identificar al cliente; con el servicio basta el consumidor final
        $servicio = $this->producto('S001');

        Livewire::test(PuntoDeVenta::class)->call('agregar', $servicio->id)->call('cobrar')->assertSee('Venta registrada');

        $c = Comprobante::sole();
        $this->assertSame('80.00', $c->op_gravadas);
        $this->assertSame('14.40', $c->igv);
        $this->assertSame('94.40', $c->total);
    }

    public function test_en_el_formulario_editar_un_precio_recalcula_el_otro(): void
    {
        $laptop = $this->producto('P001');
        $tabla = Livewire::test(ManageProductos::class);
        $editar = fn () => $tabla->mountAction(TestAction::make('edit')->table($laptop));

        // Al abrir, el precio al cliente ya viene calculado
        $editar()->assertSchemaStateSet(['precio_unitario' => '2499.00', 'precio_con_igv' => '2948.82']);

        // Cambiar lo que paga el cliente ajusta el precio base
        $editar()->fillForm(['precio_con_igv' => '100'])->assertSchemaStateSet(['precio_unitario' => '84.7457627119']);

        // Cambiar el precio base ajusta lo que paga el cliente
        $editar()->fillForm(['precio_unitario' => '200'])->assertSchemaStateSet(['precio_con_igv' => '236.00']);

        // Exonerado: no hay IGV que sumar
        $editar()->fillForm(['tipo_afectacion_igv' => '20'])->assertSchemaStateSet(['precio_con_igv' => '200.00']);
    }

    public function test_al_guardar_se_conserva_el_precio_base_y_no_el_campo_calculado(): void
    {
        $laptop = $this->producto('P001');

        Livewire::test(ManageProductos::class)
            ->callAction(TestAction::make('edit')->table($laptop), ['precio_con_igv' => '100'])
            ->assertHasNoActionErrors();

        $laptop->refresh();
        $this->assertSame('84.7457627119', $laptop->precio_unitario);
        $this->assertSame('100.0000', $laptop->precioConIgv(), 'Ida y vuelta sin perder centavos');
    }

    private function servicioDe(string $base): Producto
    {
        $servicio = $this->producto('S001');
        $servicio->update(['precio_unitario' => $base]);

        return $servicio->refresh();
    }

    private function venderCien(Producto $producto): Comprobante
    {
        Livewire::test(PuntoDeVenta::class)
            ->call('agregar', $producto->id)
            ->set('carrito.p'.$producto->id.'.cantidad', '100')
            ->call('cobrar')
            ->assertSee('Venta registrada');

        return Comprobante::sole();
    }

    public function test_un_precio_con_igv_de_dos_decimales_vuelve_exacto(): void
    {
        $producto = $this->servicioDe(Producto::quitarIgv('1.00', $this->producto('S001')->tipo_afectacion_igv));

        $this->assertSame('1.0000', $producto->precioConIgv());
        $this->assertSame('100.00', $this->venderCien($producto)->total);
    }

    public function test_el_punto_de_venta_cobra_un_precio_con_mas_de_dos_decimales(): void
    {
        // 0.85 + IGV = 1.003: the cart must use the same price the server charges
        $this->assertSame('100.30', $this->venderCien($this->servicioDe('0.85'))->total);
    }

    public function test_la_migracion_repara_solo_los_precios_cortados_a_cuatro_decimales(): void
    {
        $cortado = $this->producto('S001');
        $escrito = $this->producto('P001');
        $exonerado = $this->producto('L001');
        DB::table('productos')->where('id', $cortado->id)->update(['precio_unitario' => '0.8475']);
        DB::table('productos')->where('id', $escrito->id)->update(['precio_unitario' => '0.85']);
        DB::table('productos')->where('id', $exonerado->id)->update(['precio_unitario' => '0.8475']);

        (require database_path('migrations/2026_12_31_000001_precio_producto_con_10_decimales.php'))->repararPrecios();

        $this->assertSame('0.8474576271', $cortado->refresh()->precio_unitario);
        $this->assertSame('1.0000', $cortado->precioConIgv());
        $this->assertSame('0.8500000000', $escrito->refresh()->precio_unitario, 'A base price typed as such stays');
        $this->assertSame('0.8475000000', $exonerado->refresh()->precio_unitario, 'No IGV, nothing was cut');
    }
}
