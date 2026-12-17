<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoComprobante;

/** Respuesta normalizada de un PSE a una guía de remisión. */
final class RespuestaGuia
{
    public function __construct(
        public readonly EstadoComprobante $estado,
        public readonly ?string $mensaje = null,
        public readonly ?string $hash = null,
        public readonly bool $enviada = false,  // SUNAT ya la recibió: de ahora en adelante solo se consulta
        public readonly ?int $httpStatus = null,
        public readonly ?string $codigo = null,
    ) {}
}
