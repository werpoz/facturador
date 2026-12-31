<?php

/*
 * Several processes try to go past the monthly document limit at once (needs MySQL/MariaDB).
 *   preparar          sets a blocking limit of 10 documents
 *   emitir <n>        even processes sell through the point of sale, odd ones issue a draft
 *   contar            checks that exactly 10 documents were numbered
 */
use App\Enums\AlExceder;
use App\Enums\EstadoComprobante;
use App\Enums\MedioPago;
use App\Enums\TipoComprobante;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Services\Facturacion\EmisionService;
use App\Services\Ventas\VentaRapidaService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const LIMIT = 10;
$company = Empresa::oldest('id')->first();

if ($argv[1] === 'preparar') {
    $company->suscripcion()->updateOrCreate([], ['limite_documentos' => LIMIT, 'limite_usuarios' => null, 'precio' => 1,
        'precio_excedente' => 1, 'al_exceder' => AlExceder::Bloquear, 'inicio' => today(), 'vence' => today()->addYear()]);
    exit(0);
}

if ($argv[1] === 'contar') {
    $issued = Comprobante::query()->whereNotNull('correlativo')->count();
    echo ($issued === LIMIT ? '  ✓' : '  ✗').' documentos emitidos con tope '.LIMIT.": {$issued}\n";
    exit($issued === LIMIT ? 0 : 1);
}

$series = $company->series()->where('serie', 'B001')->first();
$client = $company->clientes()->where('tipo_documento', '1')->first();
$product = $company->productos()->where('activo', true)->where('precio_unitario', '<', 500)->first();

for ($i = 0; $i < 4; $i++) {
    try {
        if ((int) $argv[2] % 2 === 0) {
            app(VentaRapidaService::class)->registrar($company, TipoComprobante::Boleta, $client->id,
                [['producto_id' => $product->id, 'cantidad' => 1]], MedioPago::Efectivo);

            continue;
        }

        $document = $company->comprobantes()->create(['cliente_id' => $client->id, 'serie_id' => $series->id,
            'tipo_comprobante' => TipoComprobante::Boleta, 'serie' => $series->serie, 'fecha_emision' => today(),
            'estado' => EstadoComprobante::Borrador]);
        $document->items()->create(['descripcion' => 'P', 'cantidad' => 1, 'precio_unitario' => 10,
            'tipo_afectacion_igv' => '10', 'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0]);
        app(EmisionService::class)->emitir($document);
    } catch (ValidationException) {
        // Expected once the limit is reached
    } catch (Throwable $t) {
        echo 'ERROR '.get_class($t).': '.substr($t->getMessage(), 0, 300)."\n";
    }
}
