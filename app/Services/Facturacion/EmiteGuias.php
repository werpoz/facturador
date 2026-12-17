<?php

namespace App\Services\Facturacion;

use App\Models\GuiaRemision;

/** Proveedores que saben emitir guías de remisión electrónicas. SUNAT las procesa aparte: se envían y luego se consulta. */
interface EmiteGuias
{
    /** Firma y envía la guía. Lanza una excepción si el problema es temporal, para que se reintente. */
    public function enviarGuia(GuiaRemision $guia): RespuestaGuia;

    public function consultarGuia(GuiaRemision $guia): RespuestaGuia;
}
