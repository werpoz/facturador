<?php

/*
 * Varios procesos registran a la vez compras de los mismos productos (necesita MySQL/MariaDB).
 * Resultado esperado: ningún bloqueo mutuo y el stock sube exactamente lo comprado.
 *
 *   for i in 1 2 3 4 5 6 7 8; do php tests/Concurrencia/comprar_en_paralelo.php 10 & done; wait
 */
use App\Models\Empresa;
use App\Models\User;
use App\Services\Compras\CompraService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

auth()->login(User::where('email', 'admin@demo.pe')->firstOrFail());
$empresa = Empresa::oldest('id')->first();
$productos = $empresa->productos()->where('controla_stock', true)->orderBy('id')->limit(2)->pluck('id')->all();
$proveedor = $empresa->proveedores()->firstOrFail()->id;
$proceso = getmypid() % 1000; // serie distinta por proceso: no compiten por el mismo documento
$hechas = 0;
$errores = 0;

for ($i = 1; $i <= (int) ($argv[1] ?? 10); $i++) {
    try {
        app(CompraService::class)->registrar($empresa, [
            'proveedor_id' => $proveedor, 'tipo_documento' => '01', 'serie' => 'C'.$proceso, 'numero' => (string) $i,
            'fecha_emision' => now()->toDateString(), 'forma_pago' => 'contado', 'medio_pago' => 'efectivo',
            'items' => array_map(fn (int $id) => ['producto_id' => $id, 'cantidad' => '1', 'costo_unitario' => '1', 'tipo_afectacion_igv' => '10'], $productos),
        ]);
        $hechas++;
    } catch (Throwable $t) {
        $errores++;
        fwrite(STDERR, get_class($t).': '.substr($t->getMessage(), 0, 300)."\n");
    }
}
echo "compras=$hechas errores=$errores\n";
