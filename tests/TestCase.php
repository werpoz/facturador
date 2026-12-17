<?php

namespace Tests;

use App\Models\Comprobante;
use App\Models\Empresa;
use App\Services\Facturacion\Gior\GiorCliente;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * Conecta la empresa a un Gior falso en https://pse.test con credenciales de prueba.
     * El token se responde siempre bien; cada prueba define cómo responde la emisión.
     */
    protected function conectarGiorDePrueba(Empresa $empresa): void
    {
        $empresa->update(['pse_proveedor' => 'gior', 'pse_usuario' => 'USER-PRUEBA', 'pse_password' => 'clave']);
        config(['facturacion.gior.url_demo' => 'https://pse.test']);
        // Token ya obtenido: así cada prueba simula solo las respuestas de emisión
        app(GiorCliente::class)->recordarToken($empresa->fresh(), 'jwt-prueba', 120);
    }

    /** XML (base64) como lo devuelve Gior para un comprobante: lleva su número, fecha, total y la firma. */
    protected function giorXmlDe(Comprobante $c, string $digest = 'HASHDELXML=', ?string $total = null): string
    {
        $numero = $c->serie.'-'.str_pad((string) (int) $c->correlativo, 8, '0', STR_PAD_LEFT);

        return base64_encode('<Invoice><cbc:ID>'.$numero.'</cbc:ID><cbc:IssueDate>'.$c->fecha_emision->format('Y-m-d').'</cbc:IssueDate>'
            .'<ds:DigestValue>'.$digest.'</ds:DigestValue><cac:LegalMonetaryTotal><cbc:PayableAmount currencyID="PEN">'.($total ?? $c->total).'</cbc:PayableAmount></cac:LegalMonetaryTotal></Invoice>');
    }

    /** Respuesta de /api/cpe/sign del proveedor. */
    protected function giorFirma(string $hash = 'HASHREAL=='): PromiseInterface
    {
        return Http::response(['message' => 'El comprobante ha sido firmado con éxito.', 'xml' => base64_encode('<xml-firmado/>'), 'hash_code' => $hash]);
    }

    /** Respuesta de /api/cpe/send cuando SUNAT acepta (con observaciones si se indican). */
    protected function giorAceptado(array $observaciones = []): PromiseInterface
    {
        return Http::response([
            'message' => 'El comprobante ha sido aceptada por SUNAT/OSE.',
            'observations' => json_encode($observaciones),
            'xml' => base64_encode('<xml-aceptado/>'),
            'cdr' => base64_encode('<cdr/>'),
        ]);
    }

    /** Respuesta de /api/cpe/send cuando SUNAT rechaza de forma definitiva. */
    protected function giorRechazado(string ...$errores): PromiseInterface
    {
        return Http::response(['status' => 400, 'is_rejected' => true, 'title' => 'Comprobante rechazado por SUNAT.', 'errors' => $errores ?: ['Dato no permitido.']], 400);
    }

    /** Simula el proveedor: firma siempre bien y el envío responde lo que se indique. */
    protected function fingirGior(PromiseInterface|ResponseSequence $envio): void
    {
        Http::fake(['pse.test/api/cpe/sign' => $this->giorFirma(), 'pse.test/api/cpe/send' => $envio]);
    }
}
