<?php

/*
 * Several processes issue, at once, different invoices that deduct THE SAME advance (needs MySQL/MariaDB).
 *   preparar            an accepted advance and 8 drafts that deduct it; prints the draft ids
 *   emitir <id>         issues one of them
 *   contar <ids...>     checks that exactly one was numbered
 */
use App\Enums\TipoComprobante;
use App\Enums\TipoDocumentoIdentidad;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Facturacion\EmisionService;
use App\Services\Pedidos\PedidoService;
use App\Services\Ventas\AnticipoService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

auth()->login(User::where('email', 'admin@demo.pe')->firstOrFail());
$empresa = Empresa::oldest('id')->first();

if ($argv[1] === 'preparar') {
    $cliente = $empresa->clientes()->where('tipo_documento', TipoDocumentoIdentidad::Ruc)->firstOrFail();
    $serie = $empresa->series()->where('serie', 'F001')->value('id');
    $pedido = app(PedidoService::class)->crear($empresa, ['cliente_id' => $cliente->id], [[
        'producto_id' => null, 'codigo' => null, 'descripcion' => 'Servicio', 'unidad_medida' => 'ZZ',
        'cantidad' => '1', 'precio_unitario' => '1180', 'tipo_afectacion_igv' => '10',
    ]]);
    $anticipo = app(AnticipoService::class)->crear($pedido, TipoComprobante::Factura, $serie, '354');
    app(EmisionService::class)->emitir($anticipo);
    $anticipo->refresh();

    $primera = app(PedidoService::class)->convertir($pedido->fresh(), TipoComprobante::Factura, $serie);
    $ids = [$primera->id];
    for ($i = 1; $i < 8; $i++) {
        $copia = $primera->replicate();
        $copia->save();
        foreach ($primera->items as $item) {
            $copia->items()->create($item->replicate(['comprobante_id'])->toArray());
        }
        app(AnticipoService::class)->aplicar($copia, $anticipo);
        app(EmisionService::class)->recalcular($copia);
        $ids[] = $copia->id;
    }
    echo implode(' ', $ids)."\n";
    exit(0);
}

if ($argv[1] === 'contar') {
    $emitidos = Comprobante::query()->whereIn('id', array_slice($argv, 2))->whereNotNull('correlativo')->count();
    echo ($emitidos === 1 ? '  ✓' : '  ✗')." facturas que usaron el mismo anticipo: {$emitidos}\n";
    exit($emitidos === 1 ? 0 : 1);
}

try {
    app(EmisionService::class)->emitir(Comprobante::findOrFail((int) $argv[2]));
} catch (ValidationException) {
    // Expected for all but one
} catch (Throwable $t) {
    echo 'ERROR '.get_class($t).': '.substr($t->getMessage(), 0, 300)."\n";
}
