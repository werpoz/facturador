<?php

namespace App\Services\Facturacion;

use App\Models\ComunicacionBaja;

/** Lo que debe saber hacer un PSE para dar de baja facturas: enviar la comunicación y consultar su resultado. */
interface AnulaComprobantes
{
    /** Firma y envía la comunicación. Lanza excepción ante una falla de comunicación para que se reintente. */
    public function solicitarBaja(ComunicacionBaja $baja): RespuestaBaja;

    /** SUNAT procesa las bajas aparte: se pregunta hasta que responda. */
    public function consultarBaja(ComunicacionBaja $baja): RespuestaBaja;
}
