<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoBaja;

/** Respuesta normalizada de un PSE a una comunicación de baja. */
final class RespuestaBaja
{
    public function __construct(
        public readonly EstadoBaja $estado,
        public readonly ?string $mensaje = null,
        public readonly bool $enviada = false,  // SUNAT/OSE ya la recibió: de ahora en adelante solo se consulta
        public readonly ?int $httpStatus = null,
    ) {}
}
