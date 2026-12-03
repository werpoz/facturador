<?php

namespace Tests;

use App\Models\Empresa;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use App\Services\Facturacion\Gior\GiorCliente;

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
}
