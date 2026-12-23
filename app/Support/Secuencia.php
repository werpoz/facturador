<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Per-company internal counters (sales, quotes). */
class Secuencia
{
    /**
     * Must be called inside a transaction. The UPDATE locks only the counter row, so two
     * concurrent callers never get the same number, and a number is never reused.
     */
    public static function siguiente(int $empresaId, string $nombre): int
    {
        $contador = DB::table('secuencias')->where('empresa_id', $empresaId)->where('nombre', $nombre);

        if ($contador->increment('valor') === 0) {
            // No counter yet: create it (ignored if another process just did) and increment
            DB::table('secuencias')->insertOrIgnore(['empresa_id' => $empresaId, 'nombre' => $nombre, 'valor' => 0]);
            $contador->increment('valor');
        }

        return (int) $contador->value('valor');
    }
}
