<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\TipoComprobante;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Facturacion\EmisionService;
use App\Services\Facturacion\Gior\GiorDocumento;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Flujo real con Gior: JSON propio del proveedor, firmar → enviar → (consultar estado), y los archivos que devuelve. */
class GiorFlujoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private EmisionService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->svc = app(EmisionService::class);
    }

    /** @param array<int, array{0:string, 1:int, 2?:string}> $lineas  código, cantidad y afectación opcional */
    private function borrador(array $lineas, TipoComprobante $tipo = TipoComprobante::Boleta, string $serie = 'B001', array $extra = []): Comprobante
    {
        $c = $this->empresa->comprobantes()->create($extra + [
            'cliente_id' => $this->empresa->clientes()->where('numero_documento', $tipo === TipoComprobante::Factura ? '20100070970' : '00000000')->value('id'),
            'serie_id' => $this->empresa->series()->where('serie', $serie)->value('id'),
            'tipo_comprobante' => $tipo, 'serie' => $serie, 'fecha_emision' => today(), 'estado' => EstadoComprobante::Borrador,
        ]);
        foreach ($lineas as $l) {
            $p = $this->empresa->productos()->where('codigo', $l[0])->firstOrFail();
            $c->items()->create([
                'producto_id' => $p->id, 'codigo' => $p->codigo, 'descripcion' => $p->descripcion, 'unidad_medida' => $p->unidad_medida,
                'cantidad' => $l[1], 'precio_unitario' => $p->precioConIgv(), 'tipo_afectacion_igv' => $l[2] ?? $p->tipo_afectacion_igv,
                'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
            ]);
        }

        return $c;
    }

    /** Emite con el simulador (calcula totales y número) y arma el JSON de Gior. */
    private function documento(Comprobante $c): array
    {
        return app(GiorDocumento::class)->construir($this->svc->emitir($c)->refresh());
    }

    private function conectar(): void
    {
        $this->conectarGiorDePrueba($this->empresa);
        $this->empresa->update(['pse_proveedor' => 'gior']);
    }

    public function test_el_json_declara_cada_tipo_de_operacion_con_su_tributo(): void
    {
        // 2 mouse (gravado), 1 libro (exonerado) y 1 libro de regalo (gratuito)
        $d = $this->documento($this->borrador([['P002', 2], ['L001', 1], ['L001', 1, '11']], TipoComprobante::Factura, 'F001'));

        $this->assertSame('F001-00000001', $d['numeracion']);
        $this->assertSame('0000', $d['codigo_local_anexo_emisor']);
        $this->assertSame('0101', $d['tipo_operacion']);
        $this->assertSame('6', $d['tipo_documento_identidad_adquirente']);

        $tributos = collect($d['tributos'])->keyBy('codigo_tributo');
        $this->assertSame(['1000', '9997', '9996'], $tributos->keys()->map(fn ($k) => (string) $k)->all());
        $this->assertSame(['119.80', '21.56'], [$tributos['1000']['monto_base'], $tributos['1000']['monto_tributo']]);
        $this->assertSame('45.00', $tributos['9997']['monto_base']);
        $this->assertSame('6.86', $tributos['9996']['monto_tributo']);

        $this->assertSame('21.56', $d['monto_total_tributos'], 'Solo el IGV a pagar, no el de lo gratuito');
        $this->assertSame('164.80', $d['total_valor_venta'], 'Gravadas + exoneradas');
        $this->assertSame('186.36', $d['total']);

        [$mouse, $libro, $regalo] = $d['items'];
        $this->assertSame(['1000', '10', '18.00', '01'], [$mouse['tributos'][0]['codigo_tributo'], $mouse['tributos'][0]['tipo_afectacion_igv'], $mouse['tributos'][0]['tasa_tributo'], $mouse['codigo_precio_venta_unitario']]);
        $this->assertSame('59.900000', $mouse['valor_unitario']);
        $this->assertSame(['9997', '20', '0.00'], [$libro['tributos'][0]['codigo_tributo'], $libro['tributos'][0]['tipo_afectacion_igv'], $libro['tributos'][0]['tasa_tributo']]);
        $this->assertSame(['9996', '0.00', '02'], [$regalo['tributos'][0]['codigo_tributo'], $regalo['valor_unitario'], $regalo['codigo_precio_venta_unitario']]);
        $this->assertSame($regalo['valor_venta'], $regalo['tributos'][0]['monto_base']);
        $this->assertSame('38.135593', $regalo['precio_venta_unitario'], 'Referencia SIN IGV: valor de venta = cantidad × este precio');
    }

    public function test_el_local_y_la_direccion_del_emisor_son_los_de_la_sucursal_de_la_serie(): void
    {
        $taller = $this->empresa->sucursales()->create(['nombre' => 'Taller', 'codigo_establecimiento' => '0001', 'direccion' => 'Av. Taller 123', 'ubigeo' => '040101']);
        $this->empresa->series()->create(['tipo_comprobante' => TipoComprobante::Boleta, 'serie' => 'B002', 'sucursal_id' => $taller->id]);

        $d = $this->documento($this->borrador([['P002', 1]], serie: 'B002'));

        $this->assertSame(['0001', 'Av. Taller 123', '040101'], [$d['codigo_local_anexo_emisor'], $d['direccion_emisor'], $d['ubigeo_emisor']]);
    }

    public function test_una_nota_de_credito_declara_el_documento_que_modifica(): void
    {
        $factura = $this->svc->emitir($this->borrador([['P002', 1]], TipoComprobante::Factura, 'F001'))->refresh();
        $nota = $this->borrador([['P002', 1]], TipoComprobante::NotaCredito, 'FC01', [
            'comprobante_referencia_id' => $factura->id, 'cliente_id' => $factura->cliente_id, 'motivo_codigo' => '01', 'motivo_descripcion' => 'Anulación de la operación',
        ]);
        $factura->forceFill(['estado' => EstadoComprobante::Aceptado])->saveQuietly();

        $d = $this->documento($nota);

        $this->assertSame('01', $d['codigo_tipo_nota_credito']);
        $this->assertSame('Anulación de la operación', $d['motivo_sustenta_emision_nota_credito']);
        $this->assertSame([['numeracion' => 'F001-00000001', 'tipo_documento' => '01']], $d['documentos_afectados']);
        $this->assertArrayNotHasKey('tipo_operacion', $d);
    }

    public function test_firma_primero_envia_el_xml_firmado_y_guarda_xml_y_cdr(): void
    {
        $this->conectar();
        $this->fingirGior($this->giorAceptado());

        $c = $this->svc->emitir($this->borrador([['P002', 1]]))->refresh();

        $this->assertSame(EstadoComprobante::Aceptado, $c->estado);
        $this->assertSame('HASHREAL==', $c->hash);

        $pasos = Http::recorded()->map(fn ($par) => $par[0])->filter(fn (Request $r) => str_contains($r->url(), '/api/cpe/'))->values();
        $this->assertSame(['https://pse.test/api/cpe/sign', 'https://pse.test/api/cpe/send'], $pasos->map->url()->all());
        $this->assertSame('20000000001-03-B001-00000001', $pasos[0]['file_name']);
        $this->assertSame('B001-00000001', json_decode(base64_decode($pasos[0]['file_content']), true)['numeracion'], 'Se firma el JSON del comprobante');
        $this->assertSame(base64_encode('<xml-firmado/>'), $pasos[1]['file_content'], 'Se envía exactamente el XML que devolvió la firma');

        Storage::disk('local')->assertExists("cpe/{$this->empresa->id}/20000000001-03-B001-00000001.xml");
        Storage::disk('local')->assertExists("cpe/{$this->empresa->id}/20000000001-03-B001-00000001-cdr.xml");
        $this->assertSame(route('comprobantes.cpe', [$c, 'cdr'], false), $c->enlace_cdr);

        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail())
            ->get($c->enlace_xml)->assertOk()->assertHeader('Content-Type', 'application/xml');
    }

    public function test_los_archivos_solo_los_descarga_quien_pertenece_a_la_empresa(): void
    {
        $this->conectar();
        $this->fingirGior($this->giorAceptado());
        $c = $this->svc->emitir($this->borrador([['P002', 1]]))->refresh();

        $this->get($c->enlace_xml)->assertRedirect('/admin/login');

        $intruso = User::create(['name' => 'Intruso', 'email' => 'intruso@x.pe', 'password' => 'password']);
        $this->actingAs($intruso)->get($c->enlace_xml)->assertForbidden();
    }

    public function test_si_sunat_acepta_con_observaciones_queda_observado(): void
    {
        $this->conectar();
        $this->fingirGior($this->giorAceptado(['4252 - Dato opcional con formato no válido']));

        $this->assertSame(EstadoComprobante::Observado, $this->svc->emitir($this->borrador([['P002', 1]]))->refresh()->estado);
    }

    public function test_un_error_sin_rechazo_consulta_el_estado_y_recupera_lo_ya_aceptado(): void
    {
        $this->conectar();
        Http::fake([
            'pse.test/api/cpe/sign' => $this->giorFirma(),
            'pse.test/api/cpe/send' => Http::response(['status' => 400, 'title' => 'Ocurrieron uno o más errores de validación.', 'errors' => ['El archivo ya ha sido informado anteriormente y esta con estado aceptado.']], 400),
            'pse.test/api/cpe/*/status' => fn () => Http::response(['message' => 'Aceptada', 'document_status' => 1, 'observations' => '[]', 'xml' => $this->giorXmlDe(Comprobante::latest('id')->first()), 'cdr' => base64_encode('<cdr/>')]),
        ]);

        $this->assertSame(EstadoComprobante::Aceptado, $this->svc->emitir($this->borrador([['P002', 1]]))->refresh()->estado);
    }

    public function test_un_error_sin_rechazo_y_sin_aceptacion_no_quema_el_numero(): void
    {
        $this->conectar();
        Http::fake([
            'pse.test/api/cpe/sign' => $this->giorFirma(),
            'pse.test/api/cpe/send' => Http::response(['status' => 400, 'is_rejected' => false, 'title' => 'Error temporal.', 'errors' => ['Intente nuevamente.']], 400),
            'pse.test/api/cpe/*/status' => Http::response(['message' => 'Firmado', 'document_status' => 3]),
        ]);

        try {
            $this->svc->emitir($this->borrador([['P002', 1]]));
            $this->fail('Debió lanzar excepción para que la cola reintente');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Error temporal', $e->getMessage());
        }

        $c = Comprobante::latest('id')->first();
        $this->assertSame(EstadoComprobante::Error, $c->estado);
        $this->assertSame(1, $c->correlativo, 'Conserva su número para el reintento');
    }

    public function test_un_rechazo_de_sunat_es_definitivo_y_guarda_el_codigo_y_el_motivo(): void
    {
        $this->conectar();
        $this->fingirGior($this->giorRechazado('2800 - El tipo de documento del receptor no está permitido.'));

        $c = $this->svc->emitir($this->borrador([['P002', 1]]))->refresh();

        $this->assertSame(EstadoComprobante::Rechazado, $c->estado);
        $this->assertSame('2800', $c->sunat_codigo);
        $this->assertStringContainsString('no está permitido', $c->sunat_mensaje);
    }

    public function test_un_error_de_validacion_no_se_da_por_aceptado_aunque_el_estado_diga_lo_contrario(): void
    {
        $this->conectar();
        Http::fake([
            'pse.test/api/cpe/sign' => $this->giorFirma(),
            'pse.test/api/cpe/send' => Http::response(['status' => 400, 'title' => 'Ocurrieron uno o más errores de validación.', 'errors' => ['1036 - Número de documento en el nombre del archivo no coincide.']], 400),
            'pse.test/api/cpe/*/status' => Http::response(['message' => 'Aceptada', 'document_status' => 1]),
        ]);

        try {
            $this->svc->emitir($this->borrador([['P002', 1]]));
            $this->fail('Debió lanzar excepción');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1036', $e->getMessage());
        }

        $this->assertSame(EstadoComprobante::Error, Comprobante::latest('id')->first()->estado);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/status'));
    }

    public function test_en_una_nota_la_linea_de_regalo_lleva_impuesto_de_linea_cero_pero_en_una_factura_no(): void
    {
        $factura = $this->svc->emitir($this->borrador([['P002', 1], ['P002', 1, '11']], TipoComprobante::Factura, 'F001'))->refresh();
        $docFactura = app(GiorDocumento::class)->construir($factura);
        $this->assertSame('10.78', $docFactura['items'][1]['monto_total_tributos']);

        $factura->forceFill(['estado' => EstadoComprobante::Aceptado])->saveQuietly();
        $nota = $this->borrador([['P002', 1], ['P002', 1, '11']], TipoComprobante::NotaCredito, 'FC01', [
            'comprobante_referencia_id' => $factura->id, 'cliente_id' => $factura->cliente_id, 'motivo_codigo' => '06', 'motivo_descripcion' => 'Devolución total',
        ]);
        $docNota = $this->documento($nota);

        $this->assertSame(['0.00', '10.78'], [$docNota['items'][1]['monto_total_tributos'], $docNota['items'][1]['tributos'][0]['monto_tributo']], 'El monto queda en el tributo, no en el total de la línea');
        $this->assertSame('10.78', $docNota['items'][0]['monto_total_tributos'], 'Las líneas normales no cambian');
    }

    public function test_si_se_recupera_por_estado_el_hash_sale_del_xml_firmado(): void
    {
        $this->conectar();
        Http::fake([
            'pse.test/api/cpe/sign' => Http::response(['message' => 'No se puede firmar: ya fue informado anteriormente.'], 400),
            'pse.test/api/cpe/*/status' => fn () => Http::response(['message' => 'Aceptada', 'document_status' => 1, 'observations' => [], 'xml' => $this->giorXmlDe(Comprobante::latest('id')->first()), 'cdr' => base64_encode('<cdr/>')]),
        ]);
        $c = $this->borrador([['P002', 1]]);

        $this->assertSame('HASHDELXML=', $this->svc->emitir($c)->refresh()->hash);
    }

    /** @return array<string, array{0: callable}> */
    public static function estadosDeUnNumeroAjeno(): array
    {
        return [
            'sin XML' => [fn ($c, $t) => ['message' => 'Aceptada', 'document_status' => 1]],
            'otro total' => [fn ($c, $t) => ['message' => 'Aceptada', 'document_status' => 1, 'xml' => $t->giorXmlDe($c, total: '9999.00')]],
            'otro número' => [function ($c, $t) {
                $otro = $c->replicate();
                $otro->correlativo = 77;

                return ['message' => 'Aceptada', 'document_status' => 1, 'xml' => $t->giorXmlDe($otro)];
            }],
            'rechazado de otro' => [fn ($c, $t) => ['message' => 'Rechazada', 'document_status' => 0]],
        ];
    }

    #[DataProvider('estadosDeUnNumeroAjeno')]
    public function test_un_numero_ya_registrado_que_no_se_puede_comprobar_no_se_da_por_aceptado(callable $estado): void
    {
        $this->conectar();
        Http::fake([
            'pse.test/api/cpe/sign' => Http::response(['status' => 400, 'title' => 'Ocurrieron uno o más errores de validación.', 'errors' => ['El archivo ya ha sido informado anteriormente y esta con estado aceptado.']], 400),
            'pse.test/api/cpe/*/status' => fn () => Http::response($estado(Comprobante::latest('id')->first(), $this)),
        ]);

        try {
            $this->svc->emitir($this->borrador([['P002', 1]]));
            $this->fail('Debió lanzar excepción');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no se puede comprobar', $e->getMessage());
        }

        $c = Comprobante::latest('id')->first();
        $this->assertSame(EstadoComprobante::Error, $c->estado);
        $this->assertNull($c->hash);
        $this->assertTrue($c->requiereRevision(), 'No se reintenta: pide revisión de inmediato');
        $this->assertStringStartsWith('Requiere revisión', $c->sunat_mensaje);
    }
}
