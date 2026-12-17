<?php

namespace App\Services\Facturacion\Providers;

use App\Enums\EstadoBaja;
use App\Enums\EstadoComprobante;
use App\Models\Comprobante;
use App\Models\ComunicacionBaja;
use App\Models\GuiaRemision;
use App\Services\Facturacion\AnulaComprobantes;
use App\Services\Facturacion\EmiteGuias;
use App\Services\Facturacion\PayloadBuilder;
use App\Services\Facturacion\PseProvider;
use App\Services\Facturacion\RespuestaBaja;
use App\Services\Facturacion\RespuestaGuia;
use App\Services\Facturacion\RespuestaPse;

/**
 * Proveedor simulado para desarrollo y demos: acepta todo sin llamar a nadie.
 * Úsalo hasta tener las credenciales beta de Gior Technology.
 */
class FakeProvider implements AnulaComprobantes, EmiteGuias, PseProvider
{
    public function __construct(private PayloadBuilder $payload) {}

    public function nombre(): string
    {
        return 'fake';
    }

    public function enviar(Comprobante $comprobante): RespuestaPse
    {
        $request = $this->payload->construir($comprobante);

        return new RespuestaPse(
            estado: EstadoComprobante::Aceptado,
            codigo: '0',
            mensaje: "La {$comprobante->tipo_comprobante->getLabel()} {$comprobante->numero} ha sido aceptada (SIMULADO).",
            hash: base64_encode(sha1(json_encode($request), true)),
            httpStatus: 200,
            request: $request,
            response: ['simulado' => true],
        );
    }

    public function solicitarBaja(ComunicacionBaja $baja): RespuestaBaja
    {
        return new RespuestaBaja(EstadoBaja::Aceptada, "La comunicación de baja {$baja->identificador} ha sido aceptada (SIMULADO).", true, 200);
    }

    public function consultarBaja(ComunicacionBaja $baja): RespuestaBaja
    {
        return $this->solicitarBaja($baja);
    }

    public function enviarGuia(GuiaRemision $guia): RespuestaGuia
    {
        return new RespuestaGuia(EstadoComprobante::Aceptado, "La guía de remisión {$guia->numero} ha sido aceptada (SIMULADO).", base64_encode(sha1($guia->numero, true)), true, 200, '0');
    }

    public function consultarGuia(GuiaRemision $guia): RespuestaGuia
    {
        return $this->enviarGuia($guia);
    }
}
