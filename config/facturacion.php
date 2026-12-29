<?php

use App\Services\Facturacion\Providers\FakeProvider;
use App\Services\Facturacion\Providers\GiorProvider;

return [

    // Detractions apply to operations above this amount in soles (exactly this amount does not)
    'detraccion_monto_minimo' => 700,

    // SUNAT catalogue 59, how the detraction is paid: 001 = deposit into account
    'detraccion_medio_pago' => '001',
    // Tasa de IGV vigente (18% = 16% IGV + 2% IPM)
    'igv' => env('FACTURACION_IGV', '0.18'),

    // Monto a partir del cual una boleta exige identificar al cliente (S/ 700)
    'boleta_monto_identificacion' => env('FACTURACION_BOLETA_MONTO_ID', '700.00'),

    // Días máximos de antigüedad de la fecha de emisión al momento de enviar
    'dias_maximos_envio' => (int) env('FACTURACION_DIAS_MAXIMOS_ENVIO', 3),

    // ¿Cualquiera puede crearse una cuenta y registrar su empresa desde la pantalla de login?
    // Apagado: las empresas las da de alta un superadmin, y cada empresa invita a sus usuarios.
    'registro_abierto' => (bool) env('REGISTRO_ABIERTO', false),

    // ¿Se permite el proveedor "simulado" (no envía nada a SUNAT)?
    // Por seguridad está apagado en producción: un negocio real no puede facturar "de mentira".
    'permitir_simulador' => env('PSE_PERMITIR_SIMULADOR', env('APP_ENV', 'production') !== 'production'),

    // Two-factor is mandatory to use the backoffice. On by default in production.
    'mfa_backoffice' => (bool) env('BACKOFFICE_MFA', env('APP_ENV', 'production') === 'production'),

    // Proveedor por defecto si la empresa no tiene uno configurado: fake | gior
    'proveedor_defecto' => env('PSE_PROVEEDOR', 'fake'),

    'proveedores' => [
        'fake' => FakeProvider::class,
        'gior' => GiorProvider::class,
    ],

    // Gior Technology (https://github.com/giorsac/Gior-Technology-Services). Las credenciales NO van aquí:
    // cada empresa guarda su propio usuario y contraseña en "Datos de la empresa".
    'gior' => [
        'url_demo' => env('GIOR_URL_DEMO') ?: 'https://demo-api.sendfact.com',
        'url_produccion' => env('GIOR_URL_PRODUCCION') ?: 'https://api.sendfact.com',
        'timeout' => (int) env('GIOR_TIMEOUT', 30),
    ],
];
