<?php

namespace Tests\Feature;

use App\Enums\EstadoBaja;
use App\Enums\EstadoComprobante;
use App\Enums\EstadoVenta;
use App\Enums\TipoComprobante;
use App\Filament\Resources\Comprobantes\Pages\ViewComprobante;
use App\Jobs\EnviarBajaJob;
use App\Models\Comprobante;
use App\Models\ComunicacionBaja;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Facturacion\BajaService;
use App\Services\Facturacion\EmisionService;
use App\Services\Facturacion\Gior\GiorDocumento;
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

/** Comunicación de baja: anular una factura ante SUNAT sin emitir nota de crédito. */
class BajaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private EmisionService $emision;

    private BajaService $bajas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->emision = app(EmisionService::class);
        $this->bajas = app(BajaService::class);
        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail());
    }

    private function emitida(TipoComprobante $tipo = TipoComprobante::Factura, string $serie = 'F001', array $extra = []): Comprobante
    {
        Queue::fake();
        $doc = $tipo === TipoComprobante::Factura || str_starts_with($serie, 'F') ? '20100070970' : '45678912';
        $c = $this->empresa->comprobantes()->create($extra + [
            'cliente_id' => $this->empresa->clientes()->where('numero_documento', $doc)->value('id'),
            'serie_id' => $this->empresa->series()->where('serie', $serie)->value('id'),
            'tipo_comprobante' => $tipo, 'serie' => $serie, 'fecha_emision' => today(),
            'estado' => EstadoComprobante::Borrador, 'user_id' => auth()->id(),
        ]);
        $p = $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();
        $c->items()->create([
            'producto_id' => $p->id, 'descripcion' => $p->descripcion, 'unidad_medida' => $p->unidad_medida, 'cantidad' => 2,
            'precio_unitario' => $p->precioConIgv(), 'tipo_afectacion_igv' => $p->tipo_afectacion_igv,
            'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
        ]);
        $c = $this->emision->emitir($c)->refresh();
        $this->emision->enviar($c); // el simulador acepta

        return $c->refresh();
    }

    private function stock(): string
    {
        return (string) $this->empresa->productos()->where('codigo', 'P002')->value('stock');
    }

    public function test_dar_de_baja_una_factura_la_anula_devuelve_el_stock_y_ajusta_la_venta(): void
    {
        $antes = $this->stock();
        $factura = $this->emitida();
        $this->assertNotSame($antes, $this->stock(), 'La emisión descontó stock');

        $baja = $this->bajas->solicitar($factura, 'Error en el RUC del cliente', auth()->id());

        $this->assertMatchesRegularExpression('/^RA-\d{8}-00001$/', $baja->identificador);
        Queue::assertPushed(EnviarBajaJob::class);

        $this->assertTrue($this->bajas->procesar($baja));

        $this->assertSame(EstadoBaja::Aceptada, $baja->refresh()->estado);
        $this->assertSame(EstadoComprobante::Anulado, $factura->refresh()->estado);
        $this->assertSame($antes, $this->stock(), 'La mercadería volvió al inventario');
        $this->assertSame(EstadoVenta::Anulada, $factura->venta->refresh()->estado);
        $this->assertCount(1, auth()->user()->notifications, 'Se avisa a quien la pidió');
    }

    public function test_las_bajas_del_mismo_dia_llevan_secuencia_distinta(): void
    {
        $a = $this->bajas->solicitar($this->emitida(), 'Motivo uno', auth()->id());
        $b = $this->bajas->solicitar($this->emitida(), 'Motivo dos', auth()->id());

        $this->assertStringEndsWith('-00001', $a->identificador);
        $this->assertStringEndsWith('-00002', $b->identificador);
    }

    public function test_reglas_de_quien_se_puede_dar_de_baja(): void
    {
        $boleta = $this->emitida(TipoComprobante::Boleta, 'B001');
        $this->assertNull($this->bajas->motivoNoPuede($boleta), 'Las boletas se anulan con resumen diario');

        $factura = $this->emitida();
        $this->assertNull($this->bajas->motivoNoPuede($factura));

        // Fuera de plazo
        Comprobante::sinProteccion(fn () => $factura->forceFill(['fecha_emision' => today()->subDays(8)])->saveQuietly());
        $this->assertStringContainsString('más de 7 días', $this->bajas->motivoNoPuede($factura->refresh()));
        Comprobante::sinProteccion(fn () => $factura->forceFill(['fecha_emision' => today()->subDays(7)])->saveQuietly());
        $this->assertNull($this->bajas->motivoNoPuede($factura->refresh()), 'El día 7 todavía vale');

        // No aceptado
        Comprobante::sinProteccion(fn () => $factura->forceFill(['estado' => EstadoComprobante::Rechazado])->saveQuietly());
        $this->assertStringContainsString('aceptado', $this->bajas->motivoNoPuede($factura->refresh()));
    }

    public function test_una_factura_con_nota_de_credito_no_se_da_de_baja_pero_la_nota_si(): void
    {
        $factura = $this->emitida();
        $nota = $this->emitida(TipoComprobante::NotaCredito, 'FC01', [
            'comprobante_referencia_id' => $factura->id, 'cliente_id' => $factura->cliente_id,
            'motivo_codigo' => '06', 'motivo_descripcion' => 'Devolución total',
        ]);

        $this->assertStringContainsString('notas de crédito', $this->bajas->motivoNoPuede($factura->refresh()));
        $this->assertNull($this->bajas->motivoNoPuede($nota), 'Una nota de factura sí tiene baja');
    }

    public function test_no_se_puede_pedir_dos_veces_y_se_puede_repetir_si_fue_rechazada(): void
    {
        $factura = $this->emitida();
        $baja = $this->bajas->solicitar($factura, 'Motivo uno', auth()->id());

        $this->expectException(ValidationException::class);
        try {
            $this->bajas->solicitar($factura, 'Otra vez', auth()->id());
        } finally {
            $baja->update(['estado' => EstadoBaja::Rechazada]);
            $this->assertNull($this->bajas->motivoNoPuede($factura->refresh()), 'Rechazada: se puede volver a pedir');
        }
    }

    public function test_el_motivo_es_obligatorio_y_solo_un_administrador_puede(): void
    {
        $factura = $this->emitida();

        try {
            $this->bajas->solicitar($factura, 'ab', auth()->id());
            $this->fail('Debió exigir un motivo');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('motivo', $e->errors());
        }

        $this->actingAs(User::where('email', 'vendedor@demo.pe')->firstOrFail());
        try {
            $this->bajas->solicitar($factura, 'Motivo válido', auth()->id());
            $this->fail('El vendedor no puede dar de baja');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('permiso', $e->errors());
        }
        $this->assertSame(0, ComunicacionBaja::count());
    }

    public function test_con_gior_se_firma_se_envia_y_se_consulta_hasta_que_sunat_responde(): void
    {
        $this->conectarGiorDePrueba($this->empresa);
        $this->fingirGior($this->giorAceptado());
        $factura = $this->emitida();
        $this->assertSame(EstadoComprobante::Aceptado, $factura->estado);

        Http::swap(new Factory);
        Http::fake([
            'pse.test/api/cpe/sign' => $this->giorFirma(),
            'pse.test/api/cpe/send' => Http::response(['message' => 'La comunicación RA fue enviada correctamente a SUNAT/OSE. Pendiente de consulta.']),
            'pse.test/api/cpe/*/status' => Http::sequence()
                ->push(['message' => 'aún se encuentra en proceso en SUNAT/OSE.', 'document_status' => 4])
                ->push(['message' => 'La comunicación de baja ha sido aceptada.', 'document_status' => 1]),
        ]);
        $baja = $this->bajas->solicitar($factura, 'Error en el RUC del cliente', auth()->id());

        $this->assertFalse($this->bajas->procesar($baja), 'Enviada: falta esperar a SUNAT');
        $this->assertNotNull($baja->refresh()->enviado_at);
        $this->assertSame(EstadoComprobante::Aceptado, $factura->refresh()->estado, 'Aún no se anula');

        $this->assertFalse($this->bajas->procesar($baja), 'Sigue en proceso');
        $this->assertTrue($this->bajas->procesar($baja), 'Respondió');
        $this->assertSame(EstadoComprobante::Anulado, $factura->refresh()->estado);

        // La baja se firmó y envió una sola vez; las otras llamadas fueron consultas de estado
        Http::assertSentCount(2 + 2);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/status'));
    }

    public function test_el_json_de_la_baja_sigue_el_formato_de_gior(): void
    {
        $factura = $this->emitida();
        $baja = $this->bajas->solicitar($factura, 'Error en el RUC del cliente', auth()->id());

        $json = app(GiorDocumento::class)->construirBaja($baja->load(['empresa', 'comprobante']));

        $this->assertSame($baja->identificador, $json['identificador_comunicacion']);
        $this->assertSame(today()->format('Y-m-d'), $json['fecha_emision_documentos_dados_baja']);
        $this->assertSame($this->empresa->ruc, $json['numero_ruc_emisor']);
        $this->assertSame([[
            'codigo_tipo_documento' => '01', 'serie_documento' => 'F001', 'numero_correlativo_documento' => '00000001',
            'motivo_baja' => 'Error en el RUC del cliente',
        ]], $json['documentos_dados_baja']);
        $this->assertSame($this->empresa->ruc.'-'.$baja->identificador, app(GiorDocumento::class)->nombreArchivoBaja($baja));
    }

    public function test_si_sunat_rechaza_la_baja_el_comprobante_sigue_vigente_y_se_avisa(): void
    {
        $this->conectarGiorDePrueba($this->empresa);
        $this->fingirGior($this->giorAceptado());
        $factura = $this->emitida();
        Http::swap(new Factory);
        Http::fake([
            'pse.test/api/cpe/sign' => $this->giorFirma(),
            'pse.test/api/cpe/send' => $this->giorRechazado('2205 - Documento fuera de plazo.'),
        ]);
        $baja = $this->bajas->solicitar($factura, 'Error en el RUC del cliente', auth()->id());

        $this->assertTrue($this->bajas->procesar($baja));

        $this->assertSame(EstadoBaja::Rechazada, $baja->refresh()->estado);
        $this->assertStringContainsString('fuera de plazo', $baja->sunat_mensaje);
        $this->assertSame(EstadoComprobante::Aceptado, $factura->refresh()->estado);
        $this->assertCount(1, auth()->user()->notifications);
    }

    public function test_una_falla_de_comunicacion_se_reintenta_con_la_misma_baja(): void
    {
        $this->conectarGiorDePrueba($this->empresa);
        $this->fingirGior($this->giorAceptado());
        $factura = $this->emitida();
        Http::swap(new Factory);
        Http::fake(['pse.test/api/cpe/sign' => Http::response('caído', 503)]);
        $baja = $this->bajas->solicitar($factura, 'Error en el RUC del cliente', auth()->id());

        try {
            $this->bajas->procesar($baja);
            $this->fail('Debió lanzar excepción para que la cola reintente');
        } catch (RuntimeException) {
        }

        $this->assertSame(EstadoBaja::Error, $baja->refresh()->estado);
        $this->assertTrue($baja->estado->enCurso(), 'Sigue en curso, no se rinde');

        Http::swap(new Factory);
        Http::fake([
            'pse.test/api/cpe/sign' => $this->giorFirma(),
            'pse.test/api/cpe/send' => Http::response(['message' => 'enviada']),
            'pse.test/api/cpe/*/status' => Http::response(['message' => 'aceptada', 'document_status' => 1]),
        ]);
        $this->assertFalse($this->bajas->procesar($baja)); // se envió
        $this->assertTrue($this->bajas->procesar($baja));  // respondió
        $this->assertSame(EstadoComprobante::Anulado, $factura->refresh()->estado);
        $this->assertSame(1, ComunicacionBaja::count(), 'No se creó otra comunicación');
    }

    public function test_el_vigilante_retoma_las_bajas_que_se_quedaron_esperando(): void
    {
        $baja = $this->bajas->solicitar($this->emitida(), 'Motivo válido', auth()->id());
        $baja->forceFill(['updated_at' => now()->subHour()])->saveQuietly();
        Queue::fake();

        $this->artisan('facturacion:vigilar')->assertSuccessful();

        Queue::assertPushed(EnviarBajaJob::class, fn (EnviarBajaJob $j) => $j->bajaId === $baja->id);
    }

    public function test_la_accion_dar_de_baja_aparece_solo_donde_corresponde_y_pide_el_motivo(): void
    {
        $factura = $this->emitida();
        $boleta = $this->emitida(TipoComprobante::Boleta, 'B001');
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();

        Livewire::test(ViewComprobante::class, ['record' => $boleta->getRouteKey()])
            ->assertActionVisible('baja')
            ->assertActionHasLabel('baja', 'Anular boleta');

        Livewire::test(ViewComprobante::class, ['record' => $factura->getRouteKey()])
            ->assertActionVisible('baja')
            ->callAction('baja', ['motivo' => 'Error en el RUC del cliente'])
            ->assertNotified();

        $this->assertSame(1, ComunicacionBaja::count());
        $this->assertSame('Error en el RUC del cliente', ComunicacionBaja::first()->motivo);

        // Con la baja en curso ya no se ofrece otra
        Livewire::test(ViewComprobante::class, ['record' => $factura->getRouteKey()])->assertActionHidden('baja');
    }

    public function test_con_una_baja_en_curso_no_se_puede_emitir_una_nota_sobre_la_misma_factura(): void
    {
        $factura = $this->emitida();
        $baja = $this->bajas->solicitar($factura, 'Error en el RUC del cliente', auth()->id());

        $nota = $this->empresa->comprobantes()->create([
            'cliente_id' => $factura->cliente_id, 'serie_id' => $this->empresa->series()->where('serie', 'FC01')->value('id'),
            'tipo_comprobante' => TipoComprobante::NotaCredito, 'serie' => 'FC01', 'fecha_emision' => today(),
            'estado' => EstadoComprobante::Borrador, 'comprobante_referencia_id' => $factura->id,
            'motivo_codigo' => '06', 'motivo_descripcion' => 'Devolución total',
        ]);
        $p = $this->empresa->productos()->where('codigo', 'P002')->firstOrFail();
        $nota->items()->create([
            'producto_id' => $p->id, 'descripcion' => $p->descripcion, 'unidad_medida' => $p->unidad_medida, 'cantidad' => 2,
            'precio_unitario' => $p->precioConIgv(), 'tipo_afectacion_igv' => $p->tipo_afectacion_igv,
            'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0,
        ]);

        try {
            $this->emision->emitir($nota);
            $this->fail('Debió bloquear la nota');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('comunicación de baja en curso', implode(' ', collect($e->errors())->flatten()->all()));
        }

        // Rechazada la baja, la nota vuelve a ser posible
        $baja->update(['estado' => EstadoBaja::Rechazada]);
        $this->assertSame(EstadoComprobante::Pendiente, $this->emision->emitir($nota)->refresh()->estado);
    }

    public function test_anular_una_boleta_envia_un_resumen_con_solo_esa_boleta_y_la_anula(): void
    {
        $antes = $this->stock();
        $otra = $this->emitida(TipoComprobante::Boleta, 'B001'); // otra boleta del mismo día: NO viaja en el resumen
        $boleta = $this->emitida(TipoComprobante::Boleta, 'B001');

        $baja = $this->bajas->solicitar($boleta, 'Cliente se arrepintió', auth()->id());

        $this->assertSame(ComunicacionBaja::TIPO_RESUMEN, $baja->tipo);
        $this->assertMatchesRegularExpression('/^RC-\d{8}-00001$/', $baja->identificador);

        $this->assertTrue($this->bajas->procesar($baja));

        $this->assertSame(EstadoComprobante::Anulado, $boleta->refresh()->estado);
        $this->assertSame(EstadoComprobante::Aceptado, $otra->refresh()->estado, 'Las demás boletas del día no se tocan');
        $this->assertNotSame($antes, $this->stock(), 'Solo volvió el stock de la boleta anulada');
    }

    public function test_el_resumen_de_anulacion_lleva_solo_la_boleta_en_el_formato_de_gior(): void
    {
        $this->emitida(TipoComprobante::Boleta, 'B001');
        $boleta = $this->emitida(TipoComprobante::Boleta, 'B001');
        $baja = $this->bajas->solicitar($boleta, 'Cliente se arrepintió', auth()->id());

        $json = app(GiorDocumento::class)->construirBaja($baja->load(['empresa', 'comprobante']));

        $this->assertSame($baja->identificador, $json['identificador_resumen']);
        $this->assertSame($boleta->fecha_emision->format('Y-m-d'), $json['fecha_emision_documentos']);
        $this->assertCount(1, $json['documentos'], 'No es el resumen del día: solo la boleta anulada');

        $doc = $json['documentos'][0];
        $this->assertSame('B001-00000002', $doc['numeracion_documento']);
        $this->assertSame('03', $doc['codigo_tipo_documento']);
        $this->assertSame('3', $doc['codigo_operacion'], '3 = anular');
        $this->assertSame(number_format((float) $boleta->total, 2, '.', ''), $doc['total']);
        $this->assertSame([['total_valor_venta' => number_format((float) $boleta->op_gravadas, 2, '.', ''), 'codigo_tipo_valor_venta' => '01']], $doc['totales']);
        $this->assertSame(['1000', 'IGV', 'VAT'], [$doc['tributos'][0]['codigo_tributo'], $doc['tributos'][0]['nombre_tributo'], $doc['tributos'][0]['codigo_internacional_tributo']]);
    }

    public function test_con_gior_el_resumen_de_una_boleta_se_firma_se_envia_y_se_consulta(): void
    {
        $this->conectarGiorDePrueba($this->empresa);
        $this->fingirGior($this->giorAceptado());
        $boleta = $this->emitida(TipoComprobante::Boleta, 'B001');

        Http::swap(new Factory);
        Http::fake([
            'pse.test/api/cpe/sign' => $this->giorFirma(),
            'pse.test/api/cpe/send' => Http::response(['message' => 'El resumen diario fue enviado correctamente. Pendiente de consulta.'], 202),
            'pse.test/api/cpe/*/status' => Http::response(['message' => 'El resumen diario ha sido aceptado.', 'document_status' => 1]),
        ]);
        $baja = $this->bajas->solicitar($boleta, 'Cliente se arrepintió', auth()->id());

        $this->assertFalse($this->bajas->procesar($baja));
        $this->assertTrue($this->bajas->procesar($baja));

        $this->assertSame(EstadoComprobante::Anulado, $boleta->refresh()->estado);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/cpe/sign')
            && str_contains(base64_decode($r['file_content']), '"codigo_operacion":"3"'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), $this->empresa->ruc.'-'.$baja->identificador.'/status'));
    }

    public function test_las_notas_de_boletas_todavia_no_se_anulan_desde_aqui(): void
    {
        $boleta = $this->emitida(TipoComprobante::Boleta, 'B001');
        $nota = $this->emitida(TipoComprobante::NotaCredito, 'BC01', [
            'comprobante_referencia_id' => $boleta->id, 'cliente_id' => $boleta->cliente_id,
            'motivo_codigo' => '06', 'motivo_descripcion' => 'Devolución total',
        ]);

        $this->assertStringContainsString('notas de boletas', $this->bajas->motivoNoPuede($nota));
    }

    public function test_un_identificador_ya_registrado_en_el_proveedor_no_anula_nada_y_se_puede_volver_a_pedir(): void
    {
        $this->conectarGiorDePrueba($this->empresa);
        $this->fingirGior($this->giorAceptado());
        $boleta = $this->emitida(TipoComprobante::Boleta, 'B001');

        Http::swap(new Factory);
        Http::fake([
            'pse.test/api/cpe/sign' => Http::response(['status' => 400, 'title' => 'Ocurrieron uno o más errores de validación.', 'errors' => ['El archivo ya ha sido informado anteriormente y esta con estado aceptado.']], 400),
            'pse.test/api/cpe/*/status' => Http::response(['message' => 'aceptado (de OTRA comunicación)', 'document_status' => 1]),
        ]);
        $baja = $this->bajas->solicitar($boleta, 'Cliente se arrepintió', auth()->id());

        $this->assertTrue($this->bajas->procesar($baja), 'Se corta: reintentar no lo arregla');

        $this->assertSame(EstadoBaja::Rechazada, $baja->refresh()->estado);
        $this->assertStringContainsString('no se puede comprobar', $baja->sunat_mensaje);
        $this->assertSame(EstadoComprobante::Aceptado, $boleta->refresh()->estado, 'No se anuló con la respuesta de otro');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/status'));

        // Puede volver a pedirse y usa el siguiente identificador
        $otra = $this->bajas->solicitar($boleta, 'Cliente se arrepintió', auth()->id());
        $this->assertStringEndsWith('-00002', $otra->identificador);
    }
}
