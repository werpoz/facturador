<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\EstadoCotizacion;
use App\Enums\TipoComprobante;
use App\Exceptions\CotizacionInmutable;
use App\Filament\Resources\Comprobantes\Pages\EditComprobante;
use App\Filament\Resources\Cotizaciones\Pages\CreateCotizacion;
use App\Filament\Resources\Cotizaciones\Pages\ListCotizaciones;
use App\Filament\Resources\Cotizaciones\Pages\ViewCotizacion;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Cotizaciones\CotizacionService;
use App\Services\Facturacion\EmisionService;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CotizacionTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->como(User::oldest('id')->first());
    }

    private function como(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    private function vendedor(): void
    {
        $this->como(User::where('email', 'vendedor@demo.pe')->firstOrFail());
    }

    private function linea(?string $precio = null): array
    {
        $p = $this->empresa->productos()->where('codigo', 'S001')->firstOrFail();

        return [
            'producto_id' => $p->id, 'codigo' => $p->codigo, 'descripcion' => $p->descripcion,
            'unidad_medida' => $p->unidad_medida, 'tipo_afectacion_igv' => $p->tipo_afectacion_igv,
            'cantidad' => 1, 'precio_unitario' => $precio ?? $p->precioConIgv(),
        ];
    }

    private function cotizar(array $linea, ?Cotizacion $origen = null, bool $reemplaza = false): Cotizacion
    {
        return app(CotizacionService::class)->crear(
            $this->empresa, ['cliente_id' => $this->empresa->clientes()->firstOrFail()->id], [$linea], $origen, $reemplaza,
        );
    }

    private function convertir(Cotizacion $c): Comprobante
    {
        $serie = $this->empresa->series()->where('tipo_comprobante', TipoComprobante::Boleta)->where('activo', true)->firstOrFail();

        return app(CotizacionService::class)->convertir($c, TipoComprobante::Boleta, $serie->id);
    }

    private function cambiarPrecioDeCatalogo(): void
    {
        $this->empresa->productos()->where('codigo', 'S001')->update(['precio_unitario' => 500]);
    }

    public function test_numera_correlativo_y_calcula_con_validez_por_defecto(): void
    {
        $a = $this->cotizar($this->linea());
        $b = $this->cotizar($this->linea());

        $this->assertSame(['COT-000001', 'COT-000002'], [$a->codigo, $b->codigo]);
        $this->assertSame('94.40', $a->total);
        $this->assertSame('14.40', $a->igv);
        $this->assertTrue($a->valida_hasta->isSameDay(today()->addDays(15)));
        $this->assertSame(0, Comprobante::count());
    }

    public function test_una_cotizacion_guardada_no_se_edita_ni_se_elimina(): void
    {
        $c = $this->cotizar($this->linea());

        foreach ([fn () => $c->update(['total' => 1]), fn () => $c->items->first()->update(['cantidad' => 9]), fn () => $c->delete()] as $intento) {
            try {
                $intento();
                $this->fail('La cotización debió rechazar el cambio.');
            } catch (CotizacionInmutable) {
                $this->assertSame('94.40', $c->fresh()->total);
            }
        }
    }

    public function test_nueva_version_reemplaza_y_duplicar_no(): void
    {
        $original = $this->cotizar($this->linea());
        $copia = $this->cotizar($this->linea(), $original);
        $this->assertSame(EstadoCotizacion::Pendiente, $original->fresh()->situacion());

        $nueva = $this->cotizar($this->linea(), $original, reemplaza: true);
        $this->assertSame(EstadoCotizacion::Reemplazada, $original->fresh()->situacion());
        $this->assertSame([$original->id, $original->id], [$copia->basada_en_id, $nueva->basada_en_id]);

        $this->expectException(ValidationException::class);
        $this->convertir($original->fresh());
    }

    public function test_convertir_respeta_el_precio_cotizado_y_no_se_repite(): void
    {
        $cot = $this->cotizar($this->linea('50'));
        $this->cambiarPrecioDeCatalogo();

        $borrador = $this->convertir($cot);

        $this->assertSame(EstadoComprobante::Borrador, $borrador->estado);
        $this->assertNull($borrador->correlativo);
        $this->assertSame('50.00', $borrador->total);
        $this->assertSame(EstadoCotizacion::Convertida, $cot->fresh()->situacion());

        $this->expectException(ValidationException::class);
        $this->convertir($cot->fresh());
    }

    public function test_eliminar_el_borrador_libera_la_cotizacion(): void
    {
        $cot = $this->cotizar($this->linea());

        $this->convertir($cot)->delete();

        $this->assertTrue($cot->fresh()->convertible());
    }

    public function test_el_vendedor_emite_al_precio_cotizado_aunque_cambie_el_catalogo(): void
    {
        $this->vendedor();
        $cot = $this->cotizar($this->linea());
        $this->cambiarPrecioDeCatalogo();

        $emitido = app(EmisionService::class)->emitir($this->convertir($cot));

        $this->assertNotNull($emitido->correlativo);
        $this->assertSame('94.40', $emitido->total);
    }

    public function test_el_vendedor_no_inventa_precios(): void
    {
        $this->vendedor();

        $this->expectException(ValidationException::class);
        $this->cotizar($this->linea('1'));
    }

    public function test_el_vendedor_copia_el_precio_de_una_cotizacion_vigente(): void
    {
        $this->vendedor();
        $original = $this->cotizar($this->linea());
        $precio = $original->items->first()->precio_unitario;
        $this->cambiarPrecioDeCatalogo();

        $this->assertSame('94.40', $this->cotizar($this->linea($precio), $original)->total);

        $this->travel(16)->days();
        $this->expectException(ValidationException::class);
        $this->cotizar($this->linea($precio), $original);
    }

    public function test_una_vencida_solo_la_convierte_quien_gestiona_productos(): void
    {
        $cot = $this->cotizar($this->linea());
        $this->travel(16)->days();
        $this->assertSame(EstadoCotizacion::Vencida, $cot->fresh()->situacion());

        $this->vendedor();
        try {
            $this->convertir($cot->fresh());
            $this->fail('El vendedor no debió convertir una cotización vencida.');
        } catch (ValidationException) {
            $this->assertSame(0, Comprobante::count());
        }

        $this->como(User::oldest('id')->first());
        $this->assertSame('94.40', $this->convertir($cot->fresh())->total);
    }

    public function test_la_hoja_impresa_dice_que_no_es_comprobante_de_pago(): void
    {
        $c = $this->cotizar($this->linea());

        $this->get(route('cotizaciones.imprimir', $c))->assertOk()
            ->assertSee('COT-000001')->assertSee('no es un comprobante de pago')->assertSee('94.40');
    }

    public function test_el_listado_el_detalle_y_la_vista_previa_cargan(): void
    {
        $c = $this->cotizar($this->linea());

        Livewire::test(ListCotizaciones::class)->assertOk()->assertCanSeeTableRecords([$c])
            ->mountAction(TestAction::make('vistaPrevia')->table($c))->assertOk();
        Livewire::test(ViewCotizacion::class, ['record' => $c->id])->assertOk()->assertSee('COT-000001');
    }

    public function test_crear_desde_el_formulario_partiendo_de_otra_copia_sus_precios(): void
    {
        $original = $this->cotizar($this->linea('50'));
        $this->cambiarPrecioDeCatalogo();

        Livewire::withQueryParams(['basada' => $original->id, 'version' => 1])
            ->test(CreateCotizacion::class)->call('create')->assertHasNoFormErrors();

        $nueva = Cotizacion::latest('id')->first();
        $this->assertSame(['COT-000002', '50.00', $original->id], [$nueva->codigo, $nueva->total, $nueva->basada_en_id]);
        $this->assertSame(EstadoCotizacion::Reemplazada, $original->fresh()->situacion());
    }

    public function test_convertir_desde_el_listado_abre_el_borrador(): void
    {
        $c = $this->cotizar($this->linea());

        Livewire::test(ListCotizaciones::class)
            ->callAction(TestAction::make('convertir')->table($c))
            ->assertHasNoFormErrors();

        $this->assertNotNull($c->fresh()->comprobante_id);
    }

    public function test_el_vendedor_guarda_el_borrador_sin_perder_el_precio_cotizado(): void
    {
        $this->vendedor();
        $borrador = $this->convertir($this->cotizar($this->linea()));
        $this->cambiarPrecioDeCatalogo();

        Livewire::test(EditComprobante::class, ['record' => $borrador->id])->call('save')->assertHasNoFormErrors();

        $this->assertSame('94.40', $borrador->fresh()->total);
    }

    public function test_el_vendedor_no_abarata_cambiando_la_unidad(): void
    {
        $this->vendedor();

        $this->expectException(ValidationException::class);
        $this->cotizar(['unidad_medida' => 'KGM', 'cantidad' => '0.01'] + $this->linea());
    }

    public function test_el_vendedor_no_cambia_la_descripcion_de_un_producto(): void
    {
        $this->vendedor();

        $c = $this->cotizar(['descripcion' => 'Otra cosa'] + $this->linea());

        $this->assertNotSame('Otra cosa', $c->items->first()->descripcion);
    }

    public function test_el_vendedor_no_reusa_un_precio_de_otra_moneda(): void
    {
        $enDolares = app(CotizacionService::class)->crear($this->empresa, [
            'cliente_id' => $this->empresa->clientes()->firstOrFail()->id, 'moneda' => 'USD',
        ], [$this->linea('25')]);
        $this->vendedor();

        $this->expectException(ValidationException::class);
        $this->cotizar($this->linea('25'), $enDolares);
    }

    public function test_el_vendedor_no_cambia_la_moneda_del_borrador_cotizado(): void
    {
        $this->vendedor();
        $borrador = $this->convertir($this->cotizar($this->linea()));

        Livewire::test(EditComprobante::class, ['record' => $borrador->id])
            ->set('data.moneda', 'USD')->call('save');

        $this->assertSame('PEN', $borrador->fresh()->moneda->value);
    }

    public function test_corregir_un_numero_mal_digitado_genera_una_nueva_version(): void
    {
        $mal = $this->cotizar($this->linea('5000'));

        $form = Livewire::withQueryParams(['basada' => $mal->id, 'version' => 1])->test(CreateCotizacion::class);
        $fila = array_key_first($form->get('data.items'));
        $this->assertEquals(5000, $form->get("data.items.{$fila}.precio_unitario"), 'Se copia el precio de la original');

        $form->set("data.items.{$fila}.precio_unitario", '500')->call('create')->assertHasNoFormErrors();

        $this->assertSame('500.00', Cotizacion::latest('id')->first()->total);
        $this->assertSame(EstadoCotizacion::Reemplazada, $mal->fresh()->situacion());
        $this->assertSame('5000.00', $mal->fresh()->total);
    }

    public function test_el_listado_y_el_detalle_dicen_en_que_se_convirtio(): void
    {
        $c = $this->cotizar($this->linea());
        $borrador = $this->convertir($c);

        Livewire::test(ListCotizaciones::class)->assertSee('Boleta de venta en borrador');

        $emitido = app(EmisionService::class)->emitir($borrador);

        Livewire::test(ListCotizaciones::class)->assertSee("Boleta de venta {$emitido->numero}");
        Livewire::test(ViewCotizacion::class, ['record' => $c->id])->assertSee("Boleta de venta {$emitido->numero}");
    }
}
