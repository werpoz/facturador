<?php

namespace Tests\Feature;

use App\Enums\UnidadMedida;
use App\Filament\Resources\Productos\Pages\ManageProductos;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** A service (ZZ) has no stock; anything else keeps the switch. */
class ProductoServicioTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->firstOrFail();
        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail());
        Filament::setTenant($this->empresa);
    }

    public function test_the_form_offers_stock_control_only_for_goods(): void
    {
        Livewire::test(ManageProductos::class)
            ->mountAction('create')
            ->assertFormFieldVisible('controla_stock')
            ->set('mountedActions.0.data.unidad_medida', UnidadMedida::Servicio->value)
            ->assertFormFieldHidden('controla_stock');
    }

    public function test_a_service_is_never_saved_with_stock_control(): void
    {
        $datos = ['empresa_id' => $this->empresa->id, 'descripcion' => 'Página web', 'precio_unitario' => '1000',
            'tipo_afectacion_igv' => '10', 'controla_stock' => true, 'stock' => 5, 'stock_minimo' => 1];

        $servicio = Producto::create($datos + ['unidad_medida' => UnidadMedida::Servicio])->fresh();
        $this->assertFalse($servicio->controla_stock);
        $this->assertNull($servicio->stock_minimo);
        $this->assertSame(0, $servicio->movimientos()->count());

        $bien = Producto::create(['descripcion' => 'Laptop', 'unidad_medida' => UnidadMedida::Unidad] + $datos)->fresh();
        $this->assertTrue($bien->controla_stock);
        $this->assertSame(1, $bien->movimientos()->count());
    }
}
