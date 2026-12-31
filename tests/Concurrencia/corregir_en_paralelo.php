<?php

/*
 * Several processes press "correct and issue again" on the same rejected document (needs MySQL/MariaDB).
 *   preparar          prints the id of a rejected document
 *   corregir <id>     asks for the corrected copy
 *   contar <id>       checks that there is exactly one copy
 */
use App\Enums\EstadoComprobante;
use App\Enums\TipoComprobante;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Services\Facturacion\EmisionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argv[1] === 'preparar') {
    $company = Empresa::oldest('id')->first();
    $series = $company->series()->where('serie', 'B001')->first();
    $document = $company->comprobantes()->create(['cliente_id' => $company->clientes()->where('tipo_documento', '1')->value('id'),
        'serie_id' => $series->id, 'tipo_comprobante' => TipoComprobante::Boleta, 'serie' => $series->serie,
        'fecha_emision' => today(), 'estado' => EstadoComprobante::Borrador]);
    foreach (range(1, 20) as $line) {
        $document->items()->create(['descripcion' => "P{$line}", 'cantidad' => 1, 'precio_unitario' => 10,
            'tipo_afectacion_igv' => '10', 'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0]);
    }
    Comprobante::sinProteccion(fn () => $document->update(['estado' => EstadoComprobante::Rechazado]));
    echo $document->id;
    exit(0);
}

$id = (int) $argv[2];

if ($argv[1] === 'contar') {
    $copies = Comprobante::query()->where('reemplaza_a_id', $id)->count();
    echo ($copies === 1 ? '  ✓' : '  ✗')." copias del rechazado: {$copies}\n";
    exit($copies === 1 ? 0 : 1);
}

try {
    app(EmisionService::class)->duplicar(Comprobante::findOrFail($id));
} catch (ValidationException) {
    // Expected: another process already created the copy
} catch (Throwable $t) {
    echo 'ERROR '.get_class($t).': '.substr($t->getMessage(), 0, 300)."\n";
}
