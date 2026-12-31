<?php

namespace Tests\Feature;

use App\Enums\AlExceder;
use App\Enums\ModalidadTraslado;
use App\Enums\MotivoTraslado;
use App\Enums\Permiso;
use App\Enums\TipoComprobante;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\Comprobantes\Pages\CreateComprobante;
use App\Filament\Resources\Series\SerieResource;
use App\Filament\Resources\Sucursales\SucursalResource;
use App\Filament\Resources\Usuarios\UsuarioResource;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Suscripcion;
use App\Models\User;
use App\Services\Facturacion\EmisionService;
use App\Services\Facturacion\GuiaService;
use App\Services\Plataforma\ControlPlan;
use App\Support\Permisos;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class SuscripcionTest extends TestCase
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
    }

    private function suscribir(array $datos = []): Suscripcion
    {
        return Suscripcion::create($datos + [
            'empresa_id' => $this->empresa->id, 'limite_documentos' => 1, 'al_exceder' => AlExceder::Bloquear,
            'inicio' => today(), 'vence' => today()->addMonth(),
        ]);
    }

    private function borrador(): Comprobante
    {
        $p = $this->empresa->productos()->where('codigo', 'S001')->firstOrFail();
        $serie = $this->empresa->series()->where('tipo_comprobante', TipoComprobante::Boleta)->firstOrFail();

        $c = $this->empresa->comprobantes()->create([
            'cliente_id' => $this->empresa->clientes()->firstOrFail()->id, 'serie_id' => $serie->id,
            'tipo_comprobante' => TipoComprobante::Boleta, 'serie' => $serie->serie,
            'fecha_emision' => today(), 'moneda' => 'PEN', 'forma_pago' => 'Contado', 'estado' => 'borrador',
        ]);
        $c->items()->create([
            'producto_id' => $p->id, 'descripcion' => $p->descripcion, 'unidad_medida' => $p->unidad_medida,
            'tipo_afectacion_igv' => $p->tipo_afectacion_igv, 'cantidad' => 1, 'precio_unitario' => $p->precioConIgv(),
            'valor_unitario' => 80, 'valor_venta' => 80, 'igv' => 14.4, 'total' => 94.4,
        ]);

        return $c;
    }

    private function emitir(Comprobante $c): Comprobante
    {
        return app(EmisionService::class)->emitir($c);
    }

    public function test_sin_suscripcion_no_hay_limites(): void
    {
        $this->assertNotNull($this->emitir($this->borrador())->correlativo);
        $this->assertNotNull($this->emitir($this->borrador())->correlativo);
        $this->assertNull(app(ControlPlan::class)->motivoSoloLectura($this->empresa));
    }

    public function test_al_llegar_al_tope_queda_en_solo_lectura_sin_gastar_numero(): void
    {
        $this->suscribir();
        $this->emitir($this->borrador());
        $segundo = $this->borrador();

        try {
            $this->emitir($segundo);
            $this->fail('No debió emitir por encima del tope.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('tope', collect($e->errors())->flatten()->implode(' '));
        }

        $this->assertNull($segundo->fresh()->correlativo);
        $this->assertFalse(Permisos::puede(Permiso::EmitirVentas));
        $this->assertFalse(Permisos::puede(Permiso::GestionarProductos));
        $this->assertTrue(Permisos::puede(Permiso::VerVentas));
        $this->assertTrue(Permisos::puede(Permiso::EmitirNotas), 'Anular tiene plazo ante SUNAT');
    }

    public function test_con_cobro_de_excedente_sigue_emitiendo_y_lo_cuenta(): void
    {
        $s = $this->suscribir(['al_exceder' => AlExceder::Cobrar]);
        $this->emitir($this->borrador());
        $this->emitir($this->borrador());

        $this->assertSame(1, app(ControlPlan::class)->excedentes($s));
        $this->assertTrue(Permisos::puede(Permiso::EmitirVentas));
    }

    public function test_vencida_queda_en_solo_lectura_aunque_cobre_excedente(): void
    {
        $this->suscribir(['al_exceder' => AlExceder::Cobrar, 'limite_documentos' => null]);
        $this->travel(2)->months();

        $this->assertFalse(Permisos::puede(Permiso::EmitirVentas));
        $this->expectException(ValidationException::class);
        $this->emitir($this->borrador());
    }

    public function test_un_documento_ya_numerado_se_puede_reintentar_en_solo_lectura(): void
    {
        $s = $this->suscribir(['limite_documentos' => 5]);
        $c = $this->emitir($this->borrador());
        Comprobante::sinProteccion(fn () => $c->forceFill(['estado' => 'error'])->save());
        $s->update(['vence' => today()->subDay()]);

        $this->assertSame($c->correlativo, $this->emitir($c->fresh())->correlativo);
    }

    public function test_el_tope_se_renueva_cada_mes(): void
    {
        $this->suscribir(['vence' => today()->addMonths(3)]);
        $this->emitir($this->borrador());

        $this->travel(32)->days();

        $this->assertNotNull($this->emitir($this->borrador())->correlativo);
    }

    public function test_el_periodo_no_se_desplaza_al_empezar_un_dia_31(): void
    {
        $s = $this->suscribir(['inicio' => '2027-01-31', 'vence' => '2028-01-31']);

        $this->assertSame('2027-01-31', $s->inicioDelPeriodo(Carbon::parse('2027-02-27'))->toDateString());
        $this->assertSame('2027-02-28', $s->inicioDelPeriodo(Carbon::parse('2027-02-28'))->toDateString());
        $this->assertSame('2027-03-31', $s->inicioDelPeriodo(Carbon::parse('2027-04-29'))->toDateString());
    }

    public function test_las_guias_tambien_cuentan_para_el_tope(): void
    {
        $this->empresa->series()->create(['tipo_comprobante' => TipoComprobante::Guia, 'serie' => 'T001']);
        $guia = $this->empresa->guiasRemision()->create([
            'serie_id' => $this->empresa->series()->where('serie', 'T001')->value('id'), 'serie' => 'T001',
            'fecha_emision' => today(), 'fecha_inicio_traslado' => today(), 'estado' => 'borrador',
            'motivo' => MotivoTraslado::Venta, 'modalidad' => ModalidadTraslado::Privado, 'peso_bruto' => 1, 'unidad_peso' => 'KGM',
            'destinatario_tipo_documento' => '6', 'destinatario_numero_documento' => '20100070970', 'destinatario_razon_social' => 'CLIENTE SAC',
            'vehiculo_placa' => 'F1D800', 'conductor_tipo_documento' => '1', 'conductor_numero_documento' => '12345678',
            'conductor_nombres' => 'JUAN', 'conductor_apellidos' => 'PEREZ', 'conductor_licencia' => 'Q12345678',
            'partida_ubigeo' => '150101', 'partida_direccion' => 'AV. LIMA 123', 'llegada_ubigeo' => '040101', 'llegada_direccion' => 'AV. AREQUIPA 456',
        ]);
        $guia->items()->create(['codigo' => 'P002', 'descripcion' => 'MOUSE', 'unidad_medida' => 'NIU', 'cantidad' => 2]);
        $this->suscribir();

        app(GuiaService::class)->emitir($guia);

        $this->expectException(ValidationException::class);
        $this->emitir($this->borrador());
    }

    public function test_avisa_cerca_del_tope_o_del_vencimiento_y_al_bloquear(): void
    {
        $aviso = function () {
            ControlPlan::olvidar();

            return app(ControlPlan::class)->aviso($this->empresa);
        };
        $s = $this->suscribir(['limite_documentos' => 100]);
        $this->assertNull($aviso());

        $s->update(['limite_documentos' => 1, 'al_exceder' => AlExceder::Cobrar]);
        $this->emitir($this->borrador());
        $this->assertStringContainsString('1 de 1 documentos', $aviso()['texto']);

        $s->update(['limite_documentos' => null, 'vence' => today()->addDays(3)]);
        $this->assertStringContainsString('vence el', $aviso()['texto']);

        $s->update(['vence' => today()->subDay()]);
        $this->assertTrue($aviso()['bloqueado']);
        $this->get(Filament::getPanel('admin')->getUrl($this->empresa))->assertOk()->assertSee('Solo lectura.');
    }

    public function test_en_solo_lectura_no_se_duplica_un_rechazado(): void
    {
        $s = $this->suscribir(['limite_documentos' => 5]);
        $c = $this->emitir($this->borrador());
        Comprobante::sinProteccion(fn () => $c->forceFill(['estado' => 'rechazado'])->save());
        $s->update(['vence' => today()->subDay()]);

        try {
            app(EmisionService::class)->duplicar($c->fresh());
            $this->fail('No debió duplicar.');
        } catch (ValidationException) {
            $this->assertSame(1, Comprobante::count());
        }
    }

    public function test_en_solo_lectura_se_puede_anular_con_nota_de_credito(): void
    {
        $s = $this->suscribir(['limite_documentos' => 5]);
        $boleta = $this->emitir($this->borrador())->fresh();
        $s->update(['vence' => today()->subDay()]);
        Filament::bootCurrentPanel();

        Livewire::withQueryParams(['referencia' => $boleta->id])->test(CreateComprobante::class)
            ->assertOk()
            ->fillForm(['motivo_codigo' => '01', 'motivo_descripcion' => 'Anulación'])
            ->call('guardarYEmitir')->assertHasNoFormErrors();

        $nota = Comprobante::where('tipo_comprobante', TipoComprobante::NotaCredito)->sole();
        $this->assertNotNull($nota->correlativo);
    }

    public function test_read_only_company_is_sent_to_the_list_to_create_its_credit_note(): void
    {
        $this->suscribir(['vence' => today()->subDay(), 'inicio' => today()->subMonth()]);
        Filament::bootCurrentPanel();

        Livewire::test(CreateComprobante::class)->assertRedirect(ComprobanteResource::getUrl('index'));
        $this->assertFalse(ComprobanteResource::puedeCrearVentas());
    }

    public function test_en_solo_lectura_no_se_guarda_un_borrador_de_venta(): void
    {
        $boleta = $this->issuedThenExpired();
        $serie = $this->empresa->series()->where('tipo_comprobante', TipoComprobante::Boleta)->firstOrFail();

        // The note form is the only one still reachable: forcing a receipt series through it must not save
        Livewire::withQueryParams(['referencia' => $boleta->id])->test(CreateComprobante::class)
            ->set('data.tipo_comprobante', TipoComprobante::Boleta->value)
            ->set('data.serie_id', $serie->id)
            ->call('create');

        $this->assertSame(1, Comprobante::count());
    }

    public function test_en_solo_lectura_se_consultan_series_sucursales_y_usuarios_sin_modificarlos(): void
    {
        $this->suscribir(['vence' => today()->subDay(), 'inicio' => today()->subMonth()]);

        foreach ([SerieResource::class, SucursalResource::class, UsuarioResource::class] as $recurso) {
            $this->assertTrue($recurso::canViewAny(), $recurso);
            $this->assertFalse($recurso::canCreate(), $recurso);
        }
    }

    public function test_en_solo_lectura_no_se_crean_clientes_desde_el_comprobante(): void
    {
        $boleta = $this->issuedThenExpired();

        Livewire::withQueryParams(['referencia' => $boleta->id])->test(CreateComprobante::class)
            ->assertActionDoesNotExist(TestAction::make('createOption')->schemaComponent('cliente_id'));
    }

    /** A company that issued one receipt and then let its subscription expire. */
    private function issuedThenExpired(): Comprobante
    {
        $subscription = $this->suscribir(['limite_documentos' => 5]);
        $receipt = $this->emitir($this->borrador())->fresh();
        $subscription->update(['vence' => today()->subDay()]);
        Filament::bootCurrentPanel();

        return $receipt;
    }
}
