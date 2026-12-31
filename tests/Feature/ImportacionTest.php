<?php

namespace Tests\Feature;

use App\Enums\TipoDocumentoIdentidad;
use App\Filament\Resources\Clientes\Pages\ManageClientes;
use App\Filament\Resources\Productos\Pages\ManageProductos;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Importacion\ImportadorProductos;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/** Loading products and customers from a spreadsheet. */
class ImportacionTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->entrar('admin@demo.pe');
    }

    private function entrar(string $email): void
    {
        $this->actingAs(User::where('email', $email)->firstOrFail());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    private function csv(string $contenido): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('datos.csv', $contenido);
    }

    private function xlsx(array $filas): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'x');
        $w = new Writer;
        $w->openToFile($ruta);
        foreach ($filas as $fila) {
            $w->addRow(Row::fromValues($fila));
        }
        $w->close();

        return UploadedFile::fake()->createWithContent('datos.xlsx', file_get_contents($ruta));
    }

    public function test_importa_productos_desde_excel_con_el_precio_de_venta(): void
    {
        $antes = $this->empresa->productos()->count();

        Livewire::test(ManageProductos::class)->callAction('importar', ['archivo' => $this->xlsx([
            ['codigo', 'descripcion', 'precio_venta', 'afectacion', 'unidad', 'stock'],
            ['N001', 'Cuaderno A4', 11.8, '', '', 25],
            ['N002', 'Libro de texto', 45, 'exonerado', 'NIU', ''],
        ])])->assertHasNoActionErrors();

        $this->assertSame($antes + 2, $this->empresa->productos()->count());
        $c = $this->empresa->productos()->where('codigo', 'N001')->sole();
        $this->assertSame(['10.0000000000', true, '25.0000'], [$c->precio_unitario, $c->controla_stock, $c->stock]);
        $this->assertSame(1, $c->movimientos()->count());
        $l = $this->empresa->productos()->where('codigo', 'N002')->sole();
        $this->assertSame(['45.0000000000', false], [$l->precio_unitario, $l->controla_stock]);
    }

    public function test_un_error_en_una_fila_no_importa_nada_y_dice_cual(): void
    {
        $antes = $this->empresa->productos()->count();

        $pagina = Livewire::test(ManageProductos::class)->callAction('importar', ['archivo' => $this->csv(
            "codigo;descripcion;precio_venta\nN001;Cuaderno;11,80\nN002;;5\nN003;Lapiz;gratis\n"
        )]);

        $this->assertSame($antes, $this->empresa->productos()->count());
        $pagina->assertNotified('No se importó nada');

        $ruta = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($ruta, "codigo;descripcion;precio_venta\nN001;Cuaderno;11,80\nN002;;5\nN003;Lapiz;gratis\n");
        try {
            app(ImportadorProductos::class)->importar($this->empresa, $ruta, 'csv');
            $this->fail('Imported a file with wrong rows');
        } catch (ValidationException $e) {
            $mensajes = implode(' ', $e->errors()['archivo']);
            $this->assertStringContainsString('Fila 3', $mensajes);
            $this->assertStringContainsString('Fila 4', $mensajes);
        }
    }

    public function test_lo_que_ya_existe_no_se_duplica_ni_se_pisa(): void
    {
        $existente = $this->empresa->productos()->where('codigo', 'S001')->firstOrFail();
        $antes = $this->empresa->productos()->count();

        Livewire::test(ManageProductos::class)->callAction('importar', ['archivo' => $this->csv(
            "codigo,descripcion,precio_venta\nS001,Otra cosa,999\nN001,Nuevo,10\nN001,Repetido en el archivo,10\n"
        )]);

        $this->assertSame($antes + 1, $this->empresa->productos()->count());
        $this->assertSame($existente->descripcion, $existente->fresh()->descripcion);
    }

    public function test_importa_clientes_y_recupera_el_cero_del_dni(): void
    {
        $antes = $this->empresa->clientes()->count();

        Livewire::test(ManageClientes::class)->callAction('importar', ['archivo' => $this->xlsx([
            ['tipo_documento', 'numero_documento', 'razon_social', 'email'],
            ['DNI', 1234567, 'Ana Torres', 'ana@correo.pe'],
            ['', '20601234567', 'COMERCIAL SAC', ''],
        ])])->assertHasNoActionErrors();

        $this->assertSame($antes + 2, $this->empresa->clientes()->count());
        $this->assertSame('Ana Torres', $this->empresa->clientes()->where('numero_documento', '01234567')->sole()->razon_social);
        $this->assertSame(TipoDocumentoIdentidad::Ruc, $this->empresa->clientes()->where('numero_documento', '20601234567')->sole()->tipo_documento);
    }

    public function test_quien_no_gestiona_productos_no_puede_importar(): void
    {
        $this->entrar('vendedor@demo.pe');

        Livewire::test(ManageProductos::class)->assertActionHidden('importar');
    }

    public function test_un_archivo_sin_las_columnas_necesarias_se_rechaza(): void
    {
        Livewire::test(ManageClientes::class)
            ->callAction('importar', ['archivo' => $this->csv("nombre,algo\nx,y\n")])
            ->assertNotified('No se importó nada');
    }

    public function test_descarga_la_plantilla(): void
    {
        Livewire::test(ManageProductos::class)->callAction('plantilla')->assertFileDownloaded('plantilla-productos.xlsx');
        Livewire::test(ManageClientes::class)->callAction('plantilla')->assertFileDownloaded('plantilla-clientes.xlsx');
    }

    public function test_los_miles_no_se_leen_como_decimales(): void
    {
        Livewire::test(ManageProductos::class)->callAction('importar', ['archivo' => $this->csv(
            "codigo,descripcion,precio_venta,afectacion,stock\n".
            "M1,Laptop,\"1,250\",exonerado,\"1,000\"\n".
            "M2,Servidor,\"1.250,50\",exonerado,\"0,500\"\n".
            "M3,Camion,\"1,250,000.75\",exonerado,\"11,8\"\n"
        )])->assertHasNoActionErrors();

        $leidos = $this->empresa->productos()->whereIn('codigo', ['M1', 'M2', 'M3'])->orderBy('codigo')->get()
            ->map(fn ($p) => [$p->precio_unitario, $p->stock])->all();
        $this->assertSame([['1250.0000000000', '1000.0000'], ['1250.5000000000', '0.5000'], ['1250000.7500000000', '11.8000']], $leidos);
    }

    public function test_el_error_nombra_la_fila_real_aunque_haya_filas_en_blanco(): void
    {
        $archivo = $this->xlsx([['descripcion', 'precio_venta'], ['Bueno', '10'], [], [], ['Malo', 'gratis']]);

        try {
            app(ImportadorProductos::class)->importar($this->empresa, $archivo->getRealPath(), 'xlsx');
            $this->fail('Imported a file with wrong rows');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Fila 5:', implode(' ', $e->errors()['archivo']));
        }
    }

    public function test_dos_columnas_con_el_mismo_nombre_se_rechazan(): void
    {
        Livewire::test(ManageProductos::class)
            ->callAction('importar', ['archivo' => $this->csv("descripcion,precio_venta,precio_venta\nX,10,20\n")])
            ->assertNotified('No se importó nada');
    }
}
