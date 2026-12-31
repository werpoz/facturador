<?php

namespace App\Models;

use App\Enums\TipoAfectacionIgv;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadMedida;
use App\Models\Concerns\RegistraBitacora;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Producto extends Model
{
    use RegistraBitacora;

    /** El stock cambia en cada venta: su historial es el kardex, no la bitácora */
    protected array $bitacoraIgnorar = ['stock'];

    protected static function booted(): void
    {
        // A service has nothing to count, whatever the form or an import says
        static::saving(function (Producto $p) {
            if ($p->unidad_medida === UnidadMedida::Servicio) {
                $p->controla_stock = false;
                $p->stock_minimo = null;
            }
        });

        // El stock con el que nace un producto también queda en el kardex
        static::created(function (Producto $p) {
            if ($p->controla_stock && (float) $p->stock !== 0.0) {
                MovimientoStock::create([
                    'empresa_id' => $p->empresa_id,
                    'producto_id' => $p->id,
                    'tipo' => TipoMovimientoStock::Inicial,
                    'cantidad' => $p->stock,
                    'stock_resultante' => $p->stock,
                    'user_id' => auth()->id(),
                ]);
            }
        });

        // Borrarlo arrastraría su kardex y dejaría comprobantes sin producto: con historial, se desactiva
        static::deleting(function (Producto $p) {
            if ($p->tieneHistorial()) {
                throw new \LogicException("\"{$p->descripcion}\" tiene ventas, compras o movimientos de stock: no se puede eliminar. Desactívalo.");
            }

            // Lo único que puede quedarle es su "stock inicial"; la base no deja borrar un producto con kardex
            DB::table('movimientos_stock')->where('producto_id', $p->id)->delete();
        });

        // Después de creado, el stock solo cambia a través de StockService (que escribe el kardex)
        static::updating(function (Producto $p) {
            if ($p->isDirty('stock')) {
                $p->stock = $p->getOriginal('stock');
            }
        });
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoStock::class);
    }

    /**
     * El precio del catálogo es SIN IGV. Esto es lo que paga el cliente por unidad: el precio base más el IGV
     * si la afectación lo paga (exonerado e inafecto se venden al precio base). Es el valor que usa la venta.
     */
    public function precioConIgv(): string
    {
        return self::sumarIgv((string) $this->precio_unitario, $this->tipo_afectacion_igv);
    }

    /** Precio base → lo que paga el cliente (el IGV solo se suma si la afectación lo paga). */
    public static function sumarIgv(string $base, TipoAfectacionIgv $afectacion): string
    {
        $valor = BigDecimal::of($base);

        if ($afectacion->pagaIgv()) {
            $valor = $valor->multipliedBy(BigDecimal::one()->plus(config('facturacion.igv', '0.18')));
        }

        return (string) $valor->toScale(4, RoundingMode::HalfUp);
    }

    /** Lo que paga el cliente → precio base. Es la operación inversa de sumarIgv(). */
    public static function quitarIgv(string $final, TipoAfectacionIgv $afectacion): string
    {
        $valor = BigDecimal::of($final);

        if ($afectacion->pagaIgv()) {
            $valor = $valor->dividedBy(BigDecimal::one()->plus(config('facturacion.igv', '0.18')), 10, RoundingMode::HalfUp);
        }

        return (string) $valor->toScale(10, RoundingMode::HalfUp);
    }

    public function tieneHistorial(): bool
    {
        return $this->movimientos()->where('tipo', '!=', TipoMovimientoStock::Inicial)->exists()
            || ComprobanteItem::query()->where('producto_id', $this->id)->exists()
            || CompraItem::query()->where('producto_id', $this->id)->exists()
            || PedidoItem::query()->where('producto_id', $this->id)->exists();
    }

    public function estaAgotado(): bool
    {
        return $this->controla_stock && (float) $this->stock <= 0;
    }

    public function stockBajo(): bool
    {
        return $this->controla_stock && $this->stock_minimo !== null && (float) $this->stock <= (float) $this->stock_minimo;
    }

    protected $fillable = [
        'empresa_id', 'codigo', 'codigo_barras', 'nombre', 'descripcion', 'unidad_medida',
        'precio_unitario', 'tipo_afectacion_igv', 'activo', 'detraccion_codigo',
        'controla_stock', 'stock', 'stock_minimo', 'ubicacion',
    ];

    protected function casts(): array
    {
        return [
            'unidad_medida' => UnidadMedida::class,
            'tipo_afectacion_igv' => TipoAfectacionIgv::class,
            'precio_unitario' => 'decimal:10',
            'activo' => 'boolean',
            'controla_stock' => 'boolean',
            'stock' => 'decimal:4',
            'stock_minimo' => 'decimal:4',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function etiquetaBitacora(): string
    {
        return "producto {$this->descripcion}";
    }
}
