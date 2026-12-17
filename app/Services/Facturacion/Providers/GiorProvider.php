<?php

namespace App\Services\Facturacion\Providers;

use App\Enums\EstadoBaja;
use App\Enums\EstadoComprobante;
use App\Exceptions\DocumentoNoVerificable;
use App\Models\Comprobante;
use App\Models\ComunicacionBaja;
use App\Models\Empresa;
use App\Models\GuiaRemision;
use App\Services\Facturacion\AnulaComprobantes;
use App\Services\Facturacion\EmiteGuias;
use App\Services\Facturacion\Gior\GiorCliente;
use App\Services\Facturacion\Gior\GiorDocumento;
use App\Services\Facturacion\Gior\GiorException;
use App\Services\Facturacion\PseProvider;
use App\Services\Facturacion\RespuestaBaja;
use App\Services\Facturacion\RespuestaGuia;
use App\Services\Facturacion\RespuestaPse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Integración con el PSE Gior Technology (Sendfact), según su manual de integración:
 *   1. POST /api/cpe/sign  → firma el JSON del comprobante y devuelve el XML firmado y su hash
 *   2. POST /api/cpe/send  → envía el XML firmado a SUNAT/OSE y devuelve el CDR
 *   3. GET  /api/cpe/{archivo}/status → consulta el estado (se usa si el envío falla sin ser un rechazo)
 *
 * "Rechazado" es definitivo: quema el número y devuelve el stock. Por eso SOLO se acepta como tal
 * un error que el PSE marca con `is_rejected: true`. Todo lo demás (token vencido, límite de peticiones,
 * caída, datos inválidos, respuesta que no es JSON) es un problema por resolver: se lanza excepción,
 * queda en "Error" y se reintenta con el mismo número.
 */
class GiorProvider implements AnulaComprobantes, EmiteGuias, PseProvider
{
    public function __construct(private GiorDocumento $documento, private GiorCliente $cliente) {}

    public function nombre(): string
    {
        return 'gior';
    }

    public function enviar(Comprobante $comprobante): RespuestaPse
    {
        $empresa = $comprobante->empresa;
        $archivo = $this->documento->nombreArchivo($comprobante);
        $documento = $this->documento->construir($comprobante);
        $request = ['file_name' => $archivo, 'documento' => $documento];

        // 1. Firmar
        $firma = $this->llamar($empresa, 'post', '/api/cpe/sign', [
            'file_name' => $archivo,
            'file_content' => base64_encode(json_encode($documento, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ]);
        if (! $firma->successful() || blank($firma->json('xml'))) {
            return $this->resolverFallo($firma, $comprobante, $archivo, $request, rechazoValido: false);
        }
        $hash = $firma->json('hash_code');

        // 2. Enviar
        $envio = $this->llamar($empresa, 'post', '/api/cpe/send', [
            'file_name' => $archivo,
            'file_content' => $firma->json('xml'),
        ]);
        if (! $envio->successful()) {
            return $this->resolverFallo($envio, $comprobante, $archivo, $request, rechazoValido: true, hash: $hash);
        }

        return $this->aceptado($comprobante, $archivo, $envio->status(), $request, (array) $envio->json(), $hash);
    }

    public function solicitarBaja(ComunicacionBaja $baja): RespuestaBaja
    {
        $empresa = $baja->empresa;
        $archivo = $this->documento->nombreArchivoBaja($baja);

        $firma = $this->llamar($empresa, 'post', '/api/cpe/sign', [
            'file_name' => $archivo,
            'file_content' => base64_encode(json_encode($this->documento->construirBaja($baja), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ]);
        if (! $firma->successful() || blank($firma->json('xml'))) {
            return $this->falloDeBaja($firma);
        }

        $envio = $this->llamar($empresa, 'post', '/api/cpe/send', ['file_name' => $archivo, 'file_content' => $firma->json('xml')]);
        if (! $envio->successful()) {
            return $this->falloDeBaja($envio);
        }

        // SUNAT procesa las bajas aparte: no hay CDR todavía, se consulta después
        return new RespuestaBaja(EstadoBaja::Pendiente, $envio->json('message'), enviada: true, httpStatus: $envio->status());
    }

    public function consultarBaja(ComunicacionBaja $baja): RespuestaBaja
    {
        $archivo = $this->documento->nombreArchivoBaja($baja);
        $r = $this->llamar($baja->empresa, 'get', "/api/cpe/{$archivo}/status");
        $datos = $r->json();

        if (! $r->successful() || ! is_array($datos)) {
            throw GiorException::desdeRespuesta($r->status(), $datos, $r->body());
        }

        $detalle = trim(($datos['message'] ?? '').' '.($datos['error_detail'] ?? ''));

        return match ($datos['document_status'] ?? null) {
            1 => new RespuestaBaja(EstadoBaja::Aceptada, $datos['message'] ?? 'Baja aceptada.', true, $r->status()),
            0, 5 => new RespuestaBaja(EstadoBaja::Rechazada, $detalle ?: 'La baja fue rechazada.', true, $r->status()),
            default => new RespuestaBaja(EstadoBaja::Pendiente, $datos['message'] ?? 'Sigue en proceso en SUNAT.', true, $r->status()),
        };
    }

    public function enviarGuia(GuiaRemision $guia): RespuestaGuia
    {
        $empresa = $guia->empresa;
        $archivo = $this->documento->nombreArchivoGuia($guia);

        $firma = $this->llamar($empresa, 'post', '/api/cpe/sign', [
            'file_name' => $archivo,
            'file_content' => base64_encode(json_encode($this->documento->construirGuia($guia), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ]);
        if (! $firma->successful() || blank($firma->json('xml'))) {
            return $this->falloDeGuia($firma);
        }
        $hash = $firma->json('hash_code');

        $envio = $this->llamar($empresa, 'post', '/api/cpe/send', ['file_name' => $archivo, 'file_content' => $firma->json('xml')]);
        if (! $envio->successful()) {
            return $this->falloDeGuia($envio, $hash);
        }

        // SUNAT procesa las guías aparte: el resultado (CDR) se consulta después
        return new RespuestaGuia(EstadoComprobante::Pendiente, $envio->json('message'), $hash, enviada: true, httpStatus: $envio->status());
    }

    public function consultarGuia(GuiaRemision $guia): RespuestaGuia
    {
        $archivo = $this->documento->nombreArchivoGuia($guia);
        $r = $this->llamar($guia->empresa, 'get', "/api/cpe/{$archivo}/status");
        $datos = $r->json();

        if (! $r->successful() || ! is_array($datos)) {
            throw GiorException::desdeRespuesta($r->status(), $datos, $r->body());
        }

        $detalle = trim(($datos['message'] ?? '').' '.($datos['error_detail'] ?? ''));

        return match ($datos['document_status'] ?? null) {
            1 => new RespuestaGuia(EstadoComprobante::Aceptado, $datos['message'] ?? 'Guía aceptada.', null, true, $r->status(), '0'),
            0 => new RespuestaGuia(EstadoComprobante::Rechazado, $detalle ?: 'La guía fue rechazada.', null, true, $r->status()),
            // 5 (error) también es lo que devuelve SUNAT cuando su servicio no responde: se vuelve a intentar
            default => new RespuestaGuia(EstadoComprobante::Pendiente, $detalle ?: 'Sigue en proceso en SUNAT.', null, true, $r->status()),
        };
    }

    /** Un paso de la guía no salió: rechazo definitivo, ya registrada con otro contenido, o falla que se reintenta. */
    private function falloDeGuia(Response $r, ?string $hash = null): RespuestaGuia
    {
        $json = $r->json();

        if (is_array($json) && ($json['is_rejected'] ?? false) === true) {
            $detalle = implode(' ', array_filter(Arr::flatten((array) ($json['errors'] ?? [])), 'is_scalar'));

            return new RespuestaGuia(EstadoComprobante::Rechazado, trim(($json['title'] ?? 'Guía rechazada.').' '.$detalle), $hash, true, $r->status());
        }

        if (! $r->serverError() && preg_match('/ya (ha sido|fue) (informado|registrado)/iu', json_encode($json, JSON_UNESCAPED_UNICODE) ?: '')) {
            throw new DocumentoNoVerificable('El proveedor ya tiene registrado ese número de guía y no se puede comprobar que sea esta guía. Revísala en su panel.');
        }

        throw GiorException::desdeRespuesta($r->status(), $json, $r->body());
    }

    /** Un paso de la baja no salió: rechazo definitivo, ya enviada antes, o falla que se reintenta. */
    private function falloDeBaja(Response $r): RespuestaBaja
    {
        $json = $r->json();

        if (is_array($json) && ($json['is_rejected'] ?? false) === true) {
            $detalle = implode(' ', array_filter(Arr::flatten((array) ($json['errors'] ?? [])), 'is_scalar'));

            return new RespuestaBaja(EstadoBaja::Rechazada, trim(($json['title'] ?? 'Baja rechazada.').' '.$detalle), true, $r->status());
        }

        // Un identificador que el proveedor ya tiene registrado no se puede comprobar que sea el nuestro (su
        // consulta de estado no devuelve el XML): darlo por enviado podría anular un comprobante con la respuesta de otro.
        if (! $r->serverError() && preg_match('/ya (ha sido|fue) (informado|registrado)/iu', json_encode($json, JSON_UNESCAPED_UNICODE) ?: '')) {
            throw new DocumentoNoVerificable('El proveedor ya tiene registrado ese identificador y no se puede comprobar que sea esta comunicación. Revísala en su panel; si no es tuya, vuelve a pedirla.');
        }

        throw GiorException::desdeRespuesta($r->status(), $json, $r->body());
    }

    /** @param array<string,mixed> $cuerpo */
    private function llamar(Empresa $empresa, string $metodo, string $ruta, array $cuerpo = []): Response
    {
        $http = Http::withToken($this->cliente->token($empresa))
            ->acceptJson()
            ->timeout(config('facturacion.gior.timeout'));

        $respuesta = $metodo === 'get'
            ? $http->get($this->cliente->urlBase($empresa).$ruta)
            : $http->post($this->cliente->urlBase($empresa).$ruta, $cuerpo);

        if ($respuesta->status() === 401) {
            $this->cliente->olvidarToken($empresa); // el próximo reintento pide un token nuevo
        }

        return $respuesta;
    }

    /**
     * Un paso falló. Solo es un rechazo si el envío a SUNAT lo dice explícitamente. Si el error es el 1033 (ya
     * registrado), se consulta el estado por si el documento ya fue aceptado (p. ej. un envío cuya respuesta se perdió).
     */
    private function resolverFallo(Response $r, Comprobante $c, string $archivo, array $request, bool $rechazoValido, ?string $hash = null): RespuestaPse
    {
        $json = $r->json();

        if ($rechazoValido && is_array($json) && ($json['is_rejected'] ?? false) === true) {
            return $this->rechazado($r->status(), $request, $json, $hash);
        }

        // Solo "ya registrado" pide consultar el estado: el error temporal 1033 del manual, o el aviso "El archivo ya
        // ha sido informado anteriormente". Cualquier otro fallo de validación NO significa que el documento llegó.
        $yaRegistrado = (bool) preg_match('/1033|ya (ha sido|fue) (informado|registrado)/iu', json_encode($json, JSON_UNESCAPED_UNICODE) ?: '');

        if ($yaRegistrado && ! $r->serverError()) {
            try {
                $estado = $this->llamar($c->empresa, 'get', "/api/cpe/{$archivo}/status");
                $datos = $estado->json();
                if ($estado->successful() && is_array($datos)) {
                    // Que el número exista no basta: tiene que ser ESTE documento (otro pudo usar ese número)
                    if (in_array($datos['document_status'] ?? null, [0, 1], true) && ! $this->esElMismoDocumento($c, $datos['xml'] ?? null)) {
                        throw new DocumentoNoVerificable("El proveedor ya tiene registrado {$c->numero}, pero no se puede comprobar que sea este comprobante (el XML no vino o no coincide en número, fecha y total).");
                    }

                    return match ($datos['document_status'] ?? null) {
                        1 => $this->aceptado($c, $archivo, $estado->status(), $request, $datos, $hash),
                        0 => $this->rechazado($estado->status(), $request, $datos + ['title' => $datos['message'] ?? 'Rechazado', 'errors' => [$datos['error_detail'] ?? '']], $hash),
                        default => throw GiorException::desdeRespuesta($r->status(), $json, $r->body()),
                    };
                }
            } catch (GiorException|DocumentoNoVerificable $e) {
                throw $e;
            } catch (\Throwable) {
                // la consulta no ayudó: se informa el error original
            }
        }

        throw GiorException::desdeRespuesta($r->status(), $json, $r->body());
    }

    private function rechazado(int $status, array $request, array $json, ?string $hash): RespuestaPse
    {
        $detalle = implode(' ', array_filter(Arr::flatten((array) ($json['errors'] ?? [])), 'is_scalar'));

        // Gior no manda el código de SUNAT aparte: si el primer error empieza con uno ("2800 - ..."), se rescata
        $primero = (string) Arr::first(Arr::flatten((array) ($json['errors'] ?? [])), fn ($e) => is_string($e), '');
        $codigo = preg_match('/^\D{0,15}(\d{4})\b/', $primero, $m) ? $m[1] : null;

        return new RespuestaPse(
            estado: EstadoComprobante::Rechazado,
            codigo: $codigo,
            mensaje: trim(($json['title'] ?? 'Comprobante rechazado por SUNAT.').' '.$detalle),
            hash: $hash,
            httpStatus: $status,
            request: $request,
            response: $json,
        );
    }

    private function aceptado(Comprobante $c, string $archivo, int $status, array $request, array $json, ?string $hash): RespuestaPse
    {
        $observaciones = $json['observations'] ?? [];
        if (is_string($observaciones)) {
            $observaciones = json_decode($observaciones, true) ?: [];
        }

        // Si el hash no llegó (se recuperó por consulta de estado), está dentro del XML firmado
        $hash ??= $this->hashDelXml($json['xml'] ?? null);

        $enlaceXml = $this->guardar($c, $archivo, 'xml', $json['xml'] ?? null);
        $enlaceCdr = $this->guardar($c, $archivo, 'cdr', $json['cdr'] ?? null);

        return new RespuestaPse(
            estado: $observaciones ? EstadoComprobante::Observado : EstadoComprobante::Aceptado,
            codigo: '0',
            mensaje: $json['message'] ?? null,
            hash: $hash,
            enlaceXml: $enlaceXml,
            enlaceCdr: $enlaceCdr,
            httpStatus: $status,
            request: $request,
            // El XML y el CDR (base64) ya quedan guardados como archivos: no se repiten en el registro
            response: collect($json)->map(fn ($v, $k) => in_array($k, ['xml', 'cdr'], true) && is_string($v) ? '[base64 guardado como archivo]' : $v)->all(),
        );
    }

    /** El XML que devuelve el proveedor debe traer el mismo número, fecha y total que nuestro comprobante. */
    private function esElMismoDocumento(Comprobante $c, ?string $base64): bool
    {
        $xml = $base64 ? base64_decode($base64, true) : false;
        if (! $xml) {
            return false;
        }

        $numero = $c->serie.'-'.str_pad((string) (int) $c->correlativo, 8, '0', STR_PAD_LEFT);
        $id = preg_match('#<cbc:ID>\s*([^<\s]+)\s*</cbc:ID>#', $xml, $a) ? $a[1] : null;
        $fecha = preg_match('#<cbc:IssueDate>\s*([^<\s]+)\s*</cbc:IssueDate>#', $xml, $b) ? $b[1] : null;
        $total = preg_match('#<cbc:PayableAmount[^>]*>\s*([^<\s]+)\s*</cbc:PayableAmount>#', $xml, $t) ? $t[1] : null;

        return $id === $numero
            && $fecha === $c->fecha_emision->format('Y-m-d')
            && $total !== null && bccomp($total, (string) $c->total, 2) === 0;
    }

    private function hashDelXml(?string $base64): ?string
    {
        $xml = $base64 ? base64_decode($base64, true) : false;

        return $xml && preg_match('#<(?:\w+:)?DigestValue>\s*([^<\s]+)\s*</#', $xml, $m) ? $m[1] : null;
    }

    /** Guarda el XML o el CDR (llegan en base64) y devuelve la ruta para descargarlo desde el sistema. */
    private function guardar(Comprobante $c, string $archivo, string $tipo, ?string $base64): ?string
    {
        $contenido = $base64 ? base64_decode($base64, true) : false;
        if ($contenido === false || $contenido === '') {
            return null;
        }

        if (! Storage::disk('local')->put(self::ruta($c, $tipo), $contenido)) {
            throw new RuntimeException("No se pudo guardar el {$tipo} de {$archivo}.");
        }

        return route('comprobantes.cpe', ['comprobante' => $c->id, 'tipo' => $tipo], absolute: false);
    }

    /** Dónde queda el XML o el CDR de un comprobante (disco privado). */
    public static function ruta(Comprobante $c, string $tipo): string
    {
        return "cpe/{$c->empresa_id}/".app(GiorDocumento::class)->nombreArchivo($c).($tipo === 'cdr' ? '-cdr' : '').'.xml';
    }
}
