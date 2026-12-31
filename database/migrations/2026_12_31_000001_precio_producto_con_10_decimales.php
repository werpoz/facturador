<?php

use App\Enums\TipoAfectacionIgv;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * With 4 decimals "1.00 with IGV" was stored as 0.8475 and charged as 1.0001. The base price gets
     * 10 decimals, and the prices that were cut are computed again from what the client was meant to pay.
     */
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->decimal('precio_unitario', 22, 10)->change();
        });

        $this->repararPrecios();
    }

    public function repararPrecios(): void
    {
        $factor = BigDecimal::one()->plus(config('facturacion.igv', '0.18'));
        $conIgv = array_column(array_filter(TipoAfectacionIgv::cases(), fn (TipoAfectacionIgv $a) => $a->pagaIgv()), 'value');

        DB::table('productos')->whereIn('tipo_afectacion_igv', $conIgv)->chunkById(500, function ($productos) use ($factor) {
            foreach ($productos as $producto) {
                $base = BigDecimal::of((string) $producto->precio_unitario)->toScale(10, RoundingMode::HalfUp);
                $final = $base->multipliedBy($factor)->toScale(4, RoundingMode::HalfUp)->toScale(2, RoundingMode::HalfUp);

                // Only a base that is exactly what a 2-decimal price produced; one typed as a base stays
                if ($final->dividedBy($factor, 4, RoundingMode::HalfUp)->isEqualTo($base)) {
                    DB::table('productos')->where('id', $producto->id)
                        ->update(['precio_unitario' => (string) $final->dividedBy($factor, 10, RoundingMode::HalfUp)]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->decimal('precio_unitario', 14, 4)->change();
        });
    }
};
