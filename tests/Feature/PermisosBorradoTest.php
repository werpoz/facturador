<?php

namespace Tests\Feature;

use App\Filament\Resources\Clientes\Pages\ManageClientes;
use App\Filament\Resources\Productos\Pages\ManageProductos;
use App\Filament\Resources\Proveedores\Pages\ManageProveedores;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Compras\CompraService;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Borrar exige el mismo permiso que gestionar: no basta con poder ver la lista. */
class PermisosBorradoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
    }

    private function entrarComo(string $email): void
    {
        $this->actingAs(User::where('email', $email)->firstOrFail());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    /** Un registro sin historial, que un usuario autorizado sí podría borrar */
    private function registroNuevo(string $relacion): object
    {
        return match ($relacion) {
            'proveedores' => $this->empresa->proveedores()->create(['tipo_documento' => '6', 'numero_documento' => '20999888777', 'razon_social' => 'SIN COMPRAS SAC']),
            'clientes' => $this->empresa->clientes()->create(['tipo_documento' => '6', 'numero_documento' => '20999888666', 'razon_social' => 'SIN VENTAS SAC']),
            'productos' => $this->empresa->productos()->create(['codigo' => 'ZZ1', 'descripcion' => 'Sin historial', 'unidad_medida' => 'NIU', 'precio_unitario' => '10', 'tipo_afectacion_igv' => '10']),
        };
    }

    public static function prohibidos(): array
    {
        return [
            'contador, proveedores' => ['contador@demo.pe', ManageProveedores::class, 'proveedores'],
            'contador, clientes' => ['contador@demo.pe', ManageClientes::class, 'clientes'],
            'contador, productos' => ['contador@demo.pe', ManageProductos::class, 'productos'],
            'vendedor, productos' => ['vendedor@demo.pe', ManageProductos::class, 'productos'],
        ];
    }

    #[DataProvider('prohibidos')]
    public function test_sin_permiso_no_se_puede_borrar(string $email, string $pagina, string $relacion): void
    {
        $this->entrarComo('admin@demo.pe');
        $registro = $this->registroNuevo($relacion);
        $this->entrarComo($email);

        Livewire::test($pagina)->assertActionHidden(TestAction::make('delete')->table($registro));
        $this->assertModelExists($registro);
    }

    public function test_el_administrador_si_borra_un_proveedor_sin_compras(): void
    {
        $this->entrarComo('admin@demo.pe');
        $proveedor = $this->registroNuevo('proveedores');

        Livewire::test(ManageProveedores::class)->callAction(TestAction::make('delete')->table($proveedor));

        $this->assertModelMissing($proveedor);
    }

    public function test_un_producto_comprado_no_se_borra(): void
    {
        $this->entrarComo('admin@demo.pe');
        $producto = $this->registroNuevo('productos');
        $producto->update(['controla_stock' => false]); // la compra no deja movimiento de stock
        $proveedor = $this->registroNuevo('proveedores');
        app(CompraService::class)->registrar($this->empresa, [
            'proveedor_id' => $proveedor->id, 'tipo_documento' => '01', 'serie' => 'F001', 'numero' => '77',
            'fecha_emision' => now()->toDateString(), 'forma_pago' => 'contado', 'medio_pago' => 'efectivo',
            'items' => [['producto_id' => $producto->id, 'cantidad' => '1', 'costo_unitario' => '5', 'tipo_afectacion_igv' => '10']],
        ]);

        $this->assertTrue($producto->fresh()->tieneHistorial());
        Livewire::test(ManageProductos::class)->assertActionHidden(TestAction::make('delete')->table($producto));
    }

    public function test_los_identificadores_de_compra_deben_ser_un_solo_numero(): void
    {
        $this->entrarComo('admin@demo.pe');
        $proveedor = $this->registroNuevo('proveedores');
        $producto = $this->registroNuevo('productos');

        try {
            app(CompraService::class)->registrar($this->empresa, [
                'proveedor_id' => [$proveedor->id], 'tipo_documento' => '01', 'serie' => 'F001', 'numero' => '78',
                'fecha_emision' => now()->toDateString(), 'forma_pago' => 'contado', 'medio_pago' => 'efectivo',
                'items' => [['producto_id' => [$producto->id], 'cantidad' => '1', 'costo_unitario' => '5', 'tipo_afectacion_igv' => '10']],
            ]);
            $this->fail('Se esperaba un error de validación');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('proveedor_id', $e->errors());
            $this->assertArrayHasKey('items', $e->errors());
        }
    }
}
