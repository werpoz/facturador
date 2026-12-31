<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\ModalidadTraslado;
use App\Enums\MotivoTraslado;
use App\Enums\TipoComprobante;
use App\Filament\Resources\Comprobantes\Pages\ViewComprobante;
use App\Filament\Resources\GuiasRemision\GuiaRemisionResource;
use App\Filament\Resources\GuiasRemision\Pages\CreateGuiaRemision;
use App\Filament\Resources\GuiasRemision\Pages\ListGuiasRemision;
use App\Filament\Resources\GuiasRemision\Pages\ViewGuiaRemision;
use App\Jobs\EnviarGuiaJob;
use App\Models\Empresa;
use App\Models\GuiaRemision;
use App\Models\User;
use App\Services\Facturacion\EmisionService;
use App\Services\Facturacion\Gior\GiorDocumento;
use App\Services\Facturacion\GuiaService;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Guía de remisión remitente (tipo 09). */
class GuiaRemisionTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private GuiaService $guias;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->guias = app(GuiaService::class);
        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail());
        $this->empresa->series()->create(['tipo_comprobante' => TipoComprobante::Guia, 'serie' => 'T001']);
    }

    private function borrador(array $extra = []): GuiaRemision
    {
        $g = $this->empresa->guiasRemision()->create($extra + [
            'serie_id' => $this->empresa->series()->where('serie', 'T001')->value('id'),
            'user_id' => auth()->id(), 'serie' => 'T001',
            'fecha_emision' => today(), 'fecha_inicio_traslado' => today(), 'estado' => EstadoComprobante::Borrador,
            'motivo' => MotivoTraslado::Venta, 'modalidad' => ModalidadTraslado::Privado,
            'peso_bruto' => 12.5, 'unidad_peso' => 'KGM',
            'destinatario_tipo_documento' => '6', 'destinatario_numero_documento' => '20100070970', 'destinatario_razon_social' => 'CLIENTE SAC',
            'vehiculo_placa' => 'F1D800', 'conductor_tipo_documento' => '1', 'conductor_numero_documento' => '12345678',
            'conductor_nombres' => 'JUAN', 'conductor_apellidos' => 'PEREZ LOPEZ', 'conductor_licencia' => 'Q12345678',
            'partida_ubigeo' => '150101', 'partida_direccion' => 'AV. LIMA 123', 'llegada_ubigeo' => '040101', 'llegada_direccion' => 'AV. AREQUIPA 456',
        ]);
        $g->items()->create(['codigo' => 'P002', 'descripcion' => 'MOUSE', 'unidad_medida' => 'NIU', 'cantidad' => 2]);

        return $g;
    }

    public function test_emitir_numera_la_guia_y_la_manda_a_la_cola(): void
    {
        Queue::fake();
        $g = $this->guias->emitir($this->borrador());

        $this->assertSame(1, $g->correlativo);
        $this->assertSame('T001-00000001', $g->numero);
        $this->assertSame(EstadoComprobante::Pendiente, $g->estado);
        Queue::assertPushed(EnviarGuiaJob::class);
    }

    public function test_con_el_simulador_se_acepta_y_queda_registrada(): void
    {
        Queue::fake();
        $g = $this->guias->emitir($this->borrador());

        $this->assertTrue($this->guias->procesar($g));

        $this->assertSame(EstadoComprobante::Aceptado, $g->refresh()->estado);
        $this->assertNotNull($g->hash);
    }

    public function test_una_guia_emitida_ya_no_se_modifica_ni_se_borra(): void
    {
        Queue::fake();
        $g = $this->guias->emitir($this->borrador());

        $this->expectException(\LogicException::class);
        $g->update(['peso_bruto' => 99]);
    }

    public function test_no_se_borra_una_guia_emitida(): void
    {
        Queue::fake();
        $g = $this->guias->emitir($this->borrador());

        $this->expectException(\LogicException::class);
        $g->delete();
    }

    public function test_el_numero_de_la_serie_no_salta_entre_guias(): void
    {
        Queue::fake();
        $a = $this->guias->emitir($this->borrador());
        $b = $this->guias->emitir($this->borrador());

        $this->assertSame([1, 2], [$a->correlativo, $b->correlativo]);
    }

    public function test_el_transporte_privado_pide_vehiculo_y_conductor(): void
    {
        $g = $this->borrador(['vehiculo_placa' => null, 'conductor_licencia' => null]);

        try {
            $this->guias->emitir($g);
            $this->fail('Debió rechazarla');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('vehiculo_placa', $e->errors());
            $this->assertArrayHasKey('conductor_licencia', $e->errors());
        }
        $this->assertNull($g->refresh()->correlativo, 'No se gasta número si no valida');
    }

    public function test_el_transporte_publico_pide_el_ruc_del_transportista(): void
    {
        $g = $this->borrador(['modalidad' => ModalidadTraslado::Publico, 'vehiculo_placa' => null]);

        $this->expectException(ValidationException::class);
        $this->guias->emitir($g);
    }

    public function test_el_motivo_otros_pide_descripcion(): void
    {
        $g = $this->borrador(['motivo' => MotivoTraslado::Otros]);

        try {
            $this->guias->emitir($g);
            $this->fail('Debió rechazarla');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('motivo_descripcion', $e->errors());
        }
    }

    public function test_valida_destinatario_ubigeos_y_fechas(): void
    {
        $g = $this->borrador([
            'destinatario_numero_documento' => '123', 'partida_ubigeo' => '15', 'fecha_inicio_traslado' => today()->subDay(),
        ]);

        try {
            $this->guias->emitir($g);
            $this->fail('Debió rechazarla');
        } catch (ValidationException $e) {
            $this->assertEqualsCanonicalizing(['destinatario_numero_documento', 'partida_ubigeo', 'fecha_inicio_traslado'], array_keys($e->errors()));
        }
    }

    public function test_el_json_de_gior_lleva_los_datos_de_la_guia(): void
    {
        Queue::fake();
        $g = $this->guias->emitir($this->borrador());

        $json = app(GiorDocumento::class)->construirGuia($g->load('empresa'));

        $this->assertSame('T001-00000001', $json['numeracion']);
        $this->assertSame($this->empresa->ruc, $json['numero_ruc_remitente']);
        $this->assertSame('01', $json['motivo_traslado']);
        $this->assertSame('02', $json['modalidad_traslado']);
        $this->assertSame('12.500', $json['peso_bruto_total_carga']);
        $this->assertSame('F1D800', $json['numero_placa_vehiculo_principal']);
        $this->assertSame('040101', $json['ubigeo_punto_llegada']);
        $this->assertSame([['cantidad' => '2', 'unidad_medida' => 'NIU', 'descripcion' => 'MOUSE', 'codigo' => 'P002']], $json['items']);
        $this->assertArrayNotHasKey('numero_ruc_transportista', $json);
        $this->assertSame($this->empresa->ruc.'-09-T001-00000001', app(GiorDocumento::class)->nombreArchivoGuia($g));
    }

    public function test_con_gior_se_firma_se_envia_y_luego_se_consulta(): void
    {
        $this->conectarGiorDePrueba($this->empresa);
        Queue::fake();
        $g = $this->guias->emitir($this->borrador());

        Http::swap(new Factory);
        Http::fake([
            'pse.test/api/cpe/sign' => $this->giorFirma('HASHGUIA=='),
            'pse.test/api/cpe/send' => Http::response(['message' => 'La guía fue enviada. Pendiente de consulta.'], 202),
            'pse.test/api/cpe/*/status' => Http::response(['message' => 'La guía fue aceptada.', 'document_status' => 1]),
        ]);

        $this->assertFalse($this->guias->procesar($g), 'Primero queda esperando la respuesta de SUNAT');
        $this->assertSame(EstadoComprobante::Pendiente, $g->refresh()->estado);
        $this->assertTrue($this->guias->procesar($g));

        $this->assertSame(EstadoComprobante::Aceptado, $g->refresh()->estado);
        $this->assertSame('HASHGUIA==', $g->hash);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/status') && str_contains($r->url(), $this->empresa->ruc.'-09-T001-00000001'));
    }

    public function test_un_rechazo_de_sunat_deja_la_guia_rechazada(): void
    {
        $this->conectarGiorDePrueba($this->empresa);
        Queue::fake();
        $g = $this->guias->emitir($this->borrador());

        Http::swap(new Factory);
        Http::fake([
            'pse.test/api/cpe/sign' => $this->giorFirma(),
            'pse.test/api/cpe/send' => Http::response(['title' => 'Rechazada', 'is_rejected' => true, 'errors' => ['4000 - Ubigeo inválido']], 400),
        ]);

        $this->assertTrue($this->guias->procesar($g));
        $this->assertSame(EstadoComprobante::Rechazado, $g->refresh()->estado);
        $this->assertStringContainsString('Ubigeo inválido', $g->sunat_mensaje);
    }

    public function test_si_sunat_no_responde_se_reintenta_y_no_se_da_por_rechazada(): void
    {
        $this->conectarGiorDePrueba($this->empresa);
        Queue::fake();
        $g = $this->guias->emitir($this->borrador());

        Http::swap(new Factory);
        Http::fake([
            'pse.test/api/cpe/sign' => $this->giorFirma(),
            'pse.test/api/cpe/send' => Http::response(['status' => 502, 'title' => 'Respuesta inválida', 'errors' => ['sunat no disponible']], 502),
        ]);

        try {
            $this->guias->procesar($g);
            $this->fail('Debió lanzar para que la cola reintente');
        } catch (RuntimeException) {
        }
        $this->assertSame(EstadoComprobante::Error, $g->refresh()->estado);
        $this->assertNull($g->revision_at);
    }

    public function test_tras_demasiados_intentos_pasa_a_revision_y_se_puede_reintentar(): void
    {
        $this->conectarGiorDePrueba($this->empresa);
        Queue::fake();
        $g = $this->guias->emitir($this->borrador());
        $g->update(['intentos_envio' => GuiaService::MAX_INTENTOS - 1]);

        Http::swap(new Factory);
        Http::fake(['pse.test/api/cpe/sign' => Http::response([], 503)]);

        $this->assertTrue($this->guias->procesar($g));
        $this->assertNotNull($g->refresh()->revision_at);
        $this->assertSame(EstadoComprobante::Error, $g->estado);

        $this->guias->emitir($g); // "Reintentar"
        $this->assertNull($g->refresh()->revision_at);
        $this->assertSame(EstadoComprobante::Pendiente, $g->estado);
        $this->assertSame(1, $g->correlativo, 'Reintentar conserva el mismo número');
    }

    public function test_la_pantalla_lista_y_muestra_la_guia(): void
    {
        Queue::fake();
        Filament::setTenant($this->empresa);
        $g = $this->guias->emitir($this->borrador());

        Livewire::test(ListGuiasRemision::class)->assertCanSeeTableRecords([$g])->assertSee('T001-00000001');
        Livewire::test(ViewGuiaRemision::class, ['record' => $g->getRouteKey()])
            ->assertSee('CLIENTE SAC')->assertSee('F1D800')->assertSee('AV. AREQUIPA 456');
    }

    public function test_emitir_desde_el_formulario_crea_la_guia_y_la_envia(): void
    {
        Queue::fake();
        Filament::setTenant($this->empresa);

        Livewire::test(CreateGuiaRemision::class)
            ->fillForm(['modalidad' => '02'])
            ->fillForm([
                'serie_id' => $this->empresa->series()->where('serie', 'T001')->value('id'),
                'fecha_emision' => today()->toDateString(), 'fecha_inicio_traslado' => today()->toDateString(),
                'motivo' => '01', 'modalidad' => '02', 'peso_bruto' => 5,
                'destinatario_tipo_documento' => '6', 'destinatario_numero_documento' => '20100070970', 'destinatario_razon_social' => 'CLIENTE SAC',
                'vehiculo_placa' => 'f1d-800', 'conductor_numero_documento' => '12345678', 'conductor_nombres' => 'JUAN', 'conductor_apellidos' => 'PEREZ', 'conductor_licencia' => 'Q1',
                'partida_ubigeo' => '150101', 'partida_direccion' => 'AV. LIMA 1', 'llegada_ubigeo' => '040101', 'llegada_direccion' => 'AV. AREQUIPA 2',
                'items' => [['descripcion' => 'MOUSE', 'unidad_medida' => 'NIU', 'cantidad' => 3]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $g = GuiaRemision::firstOrFail();
        $this->assertSame('T001-00000001', $g->numero);
        $this->assertSame(EstadoComprobante::Pendiente, $g->estado);
        $this->assertSame('F1D800', $g->vehiculo_placa, 'La placa se guarda sin guion y en mayúsculas');
        $this->assertCount(1, $g->items);
        Queue::assertPushed(EnviarGuiaJob::class);
    }

    public function test_un_formulario_incompleto_no_gasta_numero_ni_deja_guia(): void
    {
        Queue::fake();
        Filament::setTenant($this->empresa);

        Livewire::test(CreateGuiaRemision::class)
            ->fillForm(['modalidad' => '02'])
            ->fillForm([
                'serie_id' => $this->empresa->series()->where('serie', 'T001')->value('id'),
                'fecha_emision' => today()->toDateString(), 'fecha_inicio_traslado' => today()->toDateString(),
                'motivo' => '01', 'modalidad' => '02', 'peso_bruto' => 5,
                'destinatario_tipo_documento' => '6', 'destinatario_numero_documento' => '123', 'destinatario_razon_social' => 'X',
                'vehiculo_placa' => 'F1D800', 'conductor_numero_documento' => '12345678', 'conductor_nombres' => 'JUAN', 'conductor_apellidos' => 'PEREZ', 'conductor_licencia' => 'Q1',
                'partida_ubigeo' => '150101', 'partida_direccion' => 'A', 'llegada_ubigeo' => '040101', 'llegada_direccion' => 'B',
                'items' => [['descripcion' => 'MOUSE', 'unidad_medida' => 'NIU', 'cantidad' => 1]],
            ])
            ->call('create')
            ->assertHasFormErrors(['destinatario_numero_documento']);

        $this->assertSame(0, GuiaRemision::count());
        $this->assertSame(0, (int) $this->empresa->series()->where('serie', 'T001')->value('correlativo'));
    }

    public function test_desde_un_comprobante_aceptado_la_guia_arranca_con_su_cliente_y_sus_items(): void
    {
        Queue::fake();
        Filament::setTenant($this->empresa);
        $cliente = $this->empresa->clientes()->where('numero_documento', '20100070970')->firstOrFail();
        $c = $this->empresa->comprobantes()->create([
            'cliente_id' => $cliente->id, 'serie_id' => $this->empresa->series()->where('serie', 'F001')->value('id'),
            'tipo_comprobante' => TipoComprobante::Factura, 'serie' => 'F001', 'fecha_emision' => today(),
            'estado' => EstadoComprobante::Borrador, 'user_id' => auth()->id(),
        ]);
        $p = $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();
        $c->items()->create([
            'producto_id' => $p->id, 'codigo' => $p->codigo, 'descripcion' => $p->descripcion, 'unidad_medida' => $p->unidad_medida, 'cantidad' => 4,
            'precio_unitario' => $p->precioConIgv(), 'tipo_afectacion_igv' => $p->tipo_afectacion_igv,
            'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
        ]);
        $c = app(EmisionService::class)->emitir($c)->refresh();

        $this->get(GuiaRemisionResource::getUrl('create', ['comprobante' => $c->id, 'tenant' => $this->empresa]))
            ->assertOk()->assertSee($cliente->razon_social)->assertSee($p->descripcion);
    }

    public function test_la_impresion_marca_como_prueba_la_guia_simulada_y_nadie_ajeno_la_ve(): void
    {
        Queue::fake();
        $g = $this->guias->emitir($this->borrador());
        $this->guias->procesar($g);

        $this->get(route('guias.imprimir', $g))->assertOk()
            ->assertSee('T001-00000001')->assertSee('F1D800')->assertSee('DOCUMENTO DE PRUEBA');

        $otra = User::factory()->create();
        $this->actingAs($otra)->get(route('guias.imprimir', $g))->assertForbidden();
    }

    public function test_el_comprobante_muestra_las_guias_que_se_hicieron_desde_el_y_la_guia_manual_no_cuelga_de_nadie(): void
    {
        Queue::fake();
        Filament::setTenant($this->empresa);
        $cliente = $this->empresa->clientes()->where('numero_documento', '20100070970')->firstOrFail();
        $c = $this->empresa->comprobantes()->create([
            'cliente_id' => $cliente->id, 'serie_id' => $this->empresa->series()->where('serie', 'F001')->value('id'),
            'tipo_comprobante' => TipoComprobante::Factura, 'serie' => 'F001', 'fecha_emision' => today(),
            'estado' => EstadoComprobante::Borrador, 'user_id' => auth()->id(),
        ]);
        $p = $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();
        $c->items()->create([
            'producto_id' => $p->id, 'descripcion' => $p->descripcion, 'unidad_medida' => $p->unidad_medida, 'cantidad' => 1,
            'precio_unitario' => $p->precioConIgv(), 'tipo_afectacion_igv' => $p->tipo_afectacion_igv,
            'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
        ]);
        $c = app(EmisionService::class)->emitir($c)->refresh();

        $conComprobante = $this->guias->emitir($this->borrador(['comprobante_id' => $c->id]));
        $this->guias->emitir($this->borrador()); // manual: sin comprobante

        $this->assertSame([$conComprobante->id], $c->guias()->pluck('id')->all());
        Livewire::test(ViewComprobante::class, ['record' => $c->getRouteKey()])
            ->assertSee('Guías de remisión')->assertSee('T001-00000001')->assertDontSee('T001-00000002');
    }

    public function test_no_se_vincula_un_comprobante_sin_emitir(): void
    {
        $borradorDeVenta = $this->empresa->comprobantes()->create([
            'cliente_id' => $this->empresa->clientes()->value('id'), 'serie_id' => $this->empresa->series()->where('serie', 'B001')->value('id'),
            'tipo_comprobante' => TipoComprobante::Boleta, 'serie' => 'B001', 'fecha_emision' => today(),
            'estado' => EstadoComprobante::Borrador, 'user_id' => auth()->id(),
        ]);

        try {
            $this->guias->emitir($this->borrador(['comprobante_id' => $borradorDeVenta->id]));
            $this->fail('Debió rechazarla');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('comprobante_id', $e->errors());
        }
    }
}
