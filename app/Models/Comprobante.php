<?php

namespace App\Models;

use App\Enums\EstadoComprobante;
use App\Enums\MedioPago;
use App\Enums\Moneda;
use App\Enums\TipoComprobante;
use App\Enums\TipoDocumentoIdentidad;
use App\Exceptions\ComprobanteInmutable;
use App\Models\Concerns\RegistraBitacora;
use App\Observers\ComprobanteObserver;
use App\Support\NumeroALetras;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

#[ObservedBy(ComprobanteObserver::class)]
class Comprobante extends Model
{
    use RegistraBitacora;

    /** Cambios automáticos que no son acciones de una persona */
    protected array $bitacoraIgnorar = [
        'venta_id', 'op_gravadas', 'op_exoneradas', 'op_inafectas', 'op_gratuitas', 'igv_gratuitas', 'igv',
        'sunat_codigo', 'sunat_mensaje', 'hash', 'enlace_pdf', 'enlace_xml', 'enlace_cdr',
        'intentos_envio', 'enviado_at', 'alertado_at', 'revision_at', 'simulado', 'pse_entorno', 'serie_id', 'emitido_at',
        'cliente_tipo_documento', 'cliente_numero_documento', 'cliente_razon_social', 'cliente_direccion',
        'detraccion_porcentaje', 'detraccion_cuenta', 'detraccion_monto', 'detraccion_retenido',
    ];

    /**
     * Campos que SÍ pueden cambiar después de emitido: solo el resultado del envío.
     * Todo lo demás (cliente, fecha, montos, número...) queda congelado.
     */
    private const CAMPOS_DE_ENVIO = [
        'estado', 'simulado', 'sunat_codigo', 'sunat_mensaje', 'hash',
        'enlace_pdf', 'enlace_xml', 'enlace_cdr', 'intentos_envio', 'enviado_at', 'alertado_at', 'revision_at',
        'venta_id', 'updated_at',
    ];

    private static bool $proteccionActiva = true;

    /**
     * Comprobantes creados en esta misma petición: sus ítems iniciales no son "cambios" que auditar.
     * Vive en el contenedor con alcance de petición (no en una variable estática), para que no
     * sobreviva de una petición a otra en servidores de larga duración ni entre trabajos de la cola.
     */
    private static function recienCreados(): \ArrayObject
    {
        return app('comprobantes.recien_creados');
    }

    public static function esRecienCreado(?int $id): bool
    {
        return $id !== null && isset(self::recienCreados()[$id]);
    }

    protected static function booted(): void
    {
        static::created(function (Comprobante $c) {
            self::recienCreados()[$c->id] = true;
        });

        static::updating(function (Comprobante $c) {
            if (! self::$proteccionActiva) {
                return;
            }

            // Se pregunta a la BASE DE DATOS si ya tiene número: la copia en memoria puede ser vieja
            // (otra pestaña u otro usuario pudo emitirlo mientras tanto).
            $numero = static::query()->whereKey($c->getKey())->value('correlativo');
            if ($numero === null) {
                return; // los borradores (sin número) se editan libremente
            }

            $prohibidos = array_diff(array_keys($c->getDirty()), self::CAMPOS_DE_ENVIO);
            if ($prohibidos !== []) {
                throw new ComprobanteInmutable(
                    "El comprobante {$c->serie}-{$numero} ya fue emitido: no se puede cambiar ".implode(', ', $prohibidos).'.'
                );
            }
        });

        static::deleting(function (Comprobante $c) {
            if (self::$proteccionActiva && static::query()->whereKey($c->getKey())->value('correlativo') !== null) {
                throw new ComprobanteInmutable("El comprobante {$c->serie} ya fue emitido: no se puede eliminar.");
            }
        });
    }

    public static function estaProtegido(): bool
    {
        return self::$proteccionActiva;
    }

    /** Solo para tareas de mantenimiento controladas (p. ej. borrar los datos de prueba). */
    public static function sinProteccion(callable $tarea): mixed
    {
        self::$proteccionActiva = false;

        try {
            return $tarea();
        } finally {
            self::$proteccionActiva = true;
        }
    }

    public function etiquetaBitacora(): string
    {
        return mb_strtolower($this->tipo_comprobante->getLabel()).' '.$this->numero;
    }

    /** Advances deducted on this document. */
    public function anticiposAplicados(): HasMany
    {
        return $this->hasMany(AnticipoAplicacion::class)->orderBy('anticipo_id');
    }

    /** The order this advance was collected for. */
    public function pedidoAnticipo(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'pedido_anticipo_id');
    }

    public function cuotas(): HasMany
    {
        return $this->hasMany(Cuota::class)->orderBy('fecha')->orderBy('id');
    }

    /**
     * What the client has to pay and when. Empty for cash sales and notes.
     *
     * @return Collection<int, array{monto: string, fecha: Carbon}>
     */
    public function cronograma(): Collection
    {
        if ($this->forma_pago !== 'Credito' || $this->tipo_comprobante->esNota()) {
            return collect();
        }

        if ($this->cuotas->isNotEmpty()) {
            return $this->cuotas->sortBy('fecha')->values()
                ->map(fn (Cuota $cuota) => ['monto' => (string) $cuota->monto, 'fecha' => $cuota->fecha]);
        }

        return $this->fecha_vencimiento
            ? collect([['monto' => $this->netoACobrar(), 'fecha' => $this->fecha_vencimiento]])
            : collect();
    }

    /** What the client pays the issuer: the total minus what goes to the detraction account. */
    public function netoACobrar(): string
    {
        return (string) BigDecimal::of($this->total ?? 0)->minus($this->detraccion_retenido ?? 0)->toScale(2);
    }

    /** The quote this document was created from, if any */
    public function pedido(): HasOne
    {
        return $this->hasOne(Pedido::class);
    }

    /** Born from a quote or an order: the prices were already agreed with the client. */
    public function tienePreciosPactados(): bool
    {
        return $this->es_anticipo || $this->cotizacion !== null || $this->pedido !== null;
    }

    public function cotizacion(): HasOne
    {
        return $this->hasOne(Cotizacion::class);
    }

    protected $fillable = [
        'empresa_id', 'venta_id', 'cliente_id', 'serie_id', 'tipo_comprobante', 'serie', 'correlativo',
        'fecha_emision', 'fecha_vencimiento', 'moneda', 'forma_pago', 'medio_pago',
        'comprobante_referencia_id', 'reemplaza_a_id', 'motivo_codigo', 'motivo_descripcion',
        'op_gravadas', 'op_exoneradas', 'op_inafectas', 'op_gratuitas', 'igv_gratuitas', 'igv', 'total',
        'estado', 'sunat_codigo', 'sunat_mensaje', 'hash',
        'enlace_pdf', 'enlace_xml', 'enlace_cdr', 'intentos_envio', 'enviado_at',
        'observaciones', 'user_id', 'clave_venta', 'es_anticipo', 'pedido_anticipo_id', 'total_anticipos', 'simulado', 'alertado_at', 'revision_at', 'emitido_at',
        'cliente_tipo_documento', 'cliente_numero_documento', 'cliente_razon_social', 'cliente_direccion',
        'sujeto_detraccion', 'detraccion_omitida_motivo', 'detraccion_codigo', 'detraccion_porcentaje',
        'detraccion_cuenta', 'detraccion_monto', 'detraccion_retenido', 'tipo_cambio',
    ];

    protected function casts(): array
    {
        return [
            'tipo_comprobante' => TipoComprobante::class,
            'estado' => EstadoComprobante::class,
            'moneda' => Moneda::class,
            'fecha_emision' => 'date',
            'fecha_vencimiento' => 'date',
            'enviado_at' => 'datetime',
            'emitido_at' => 'datetime',
            'cliente_tipo_documento' => TipoDocumentoIdentidad::class,
            'alertado_at' => 'datetime',
            'revision_at' => 'datetime',
            'simulado' => 'boolean',
            'medio_pago' => MedioPago::class,
            'es_anticipo' => 'boolean',
            'total_anticipos' => 'decimal:2',
            'sujeto_detraccion' => 'boolean',
            'detraccion_porcentaje' => 'decimal:3',
            'detraccion_monto' => 'decimal:2',
            'detraccion_retenido' => 'decimal:2',
            'tipo_cambio' => 'decimal:3',
            'op_gravadas' => 'decimal:2',
            'op_exoneradas' => 'decimal:2',
            'op_inafectas' => 'decimal:2',
            'op_gratuitas' => 'decimal:2',
            'igv_gratuitas' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /** The order this document is an advance of. The final document is linked from Pedido::comprobante_id. */
    public function pedidoDelAnticipo(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'pedido_anticipo_id');
    }

    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function serieRelacion(): BelongsTo
    {
        return $this->belongsTo(Serie::class, 'serie_id');
    }

    public function referencia(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class, 'comprobante_referencia_id');
    }

    /** Guías de remisión emitidas para trasladar lo que este comprobante vendió. */
    public function guias(): HasMany
    {
        return $this->hasMany(GuiaRemision::class)->latest('id');
    }

    public function bajas(): HasMany
    {
        return $this->hasMany(ComunicacionBaja::class)->latest('id');
    }

    /** El rechazado que esta copia viene a corregir. */
    public function reemplazaA(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class, 'reemplaza_a_id');
    }

    /** La copia corregida de este rechazado, si ya existe. */
    public function reemplazo(): HasOne
    {
        return $this->hasOne(Comprobante::class, 'reemplaza_a_id');
    }

    /** Lo que requiere acción del usuario: pendiente, con error, o rechazado que aún nadie corrigió. */
    public function scopePorAtender(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereIn('estado', [EstadoComprobante::Pendiente, EstadoComprobante::Error])
            ->orWhere(fn (Builder $r) => $r->where('estado', EstadoComprobante::Rechazado)->whereDoesntHave('reemplazo')));
    }

    public function items(): HasMany
    {
        return $this->hasMany(ComprobanteItem::class)->orderBy('orden');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(LogEnvio::class)->latest();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Datos del cliente para imprimir y enviar: los congelados al emitir.
     * (Un borrador, o un comprobante anterior a esta función, usa los actuales del cliente.)
     *
     * @return array{tipo: TipoDocumentoIdentidad, numero: string, nombre: string, direccion: ?string}
     */
    public function datosCliente(): array
    {
        if ($this->cliente_numero_documento !== null) {
            return [
                'tipo' => $this->cliente_tipo_documento,
                'numero' => $this->cliente_numero_documento,
                'nombre' => $this->cliente_razon_social,
                'direccion' => $this->cliente_direccion,
            ];
        }

        return [
            'tipo' => $this->cliente->tipo_documento,
            'numero' => $this->cliente->numero_documento,
            'nombre' => $this->cliente->razon_social,
            'direccion' => $this->cliente->direccion,
        ];
    }

    /** Último día para que el comprobante llegue a SUNAT */
    public function fechaLimiteEnvio(): Carbon
    {
        return $this->fecha_emision->copy()->addDays((int) config('facturacion.dias_maximos_envio', 3));
    }

    /** Días que quedan para enviarlo (negativo = ya venció). Solo importa si aún no fue aceptado. */
    public function diasParaVencer(): int
    {
        return (int) today()->diffInDays($this->fechaLimiteEnvio(), false);
    }

    /** Se dejó de reintentar solo: necesita que una persona lo revise y pulse "Reintentar". */
    public function requiereRevision(): bool
    {
        return $this->revision_at !== null && $this->estado === EstadoComprobante::Error;
    }

    public function estaPorAtender(): bool
    {
        return $this->correlativo !== null
            && in_array($this->estado, [EstadoComprobante::Pendiente, EstadoComprobante::Error], true);
    }

    /**
     * Leyendas que SUNAT exige en el comprobante (catálogo 52).
     *
     * @return array<string, string> código => texto
     */
    public function leyendas(): array
    {
        $leyendas = ['1000' => NumeroALetras::convertir($this->total, $this->moneda->value)];

        if ($this->sujeto_detraccion) {
            $leyendas['2006'] = 'Operación sujeta a detracción';
        }

        if ((float) $this->op_gratuitas > 0) {
            $leyendas['1002'] = 'TRANSFERENCIA GRATUITA DE UN BIEN Y/O SERVICIO PRESTADO GRATUITAMENTE';
        }

        return $leyendas;
    }

    /** F001-00000123 */
    public function getNumeroAttribute(): string
    {
        if (! $this->correlativo) {
            return "{$this->serie}-(borrador)";
        }

        return $this->serie.'-'.str_pad((string) $this->correlativo, 8, '0', STR_PAD_LEFT);
    }
}
