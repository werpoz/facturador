<?php

namespace App\Models;

use App\Enums\EstadoComprobante;
use App\Enums\ModalidadTraslado;
use App\Enums\MotivoTraslado;
use App\Models\Concerns\RegistraBitacora;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Guía de remisión electrónica remitente (tipo 09): acompaña el traslado de bienes. */
class GuiaRemision extends Model
{
    use RegistraBitacora;

    protected $table = 'guias_remision';

    protected array $bitacoraIgnorar = [
        'sunat_codigo', 'sunat_mensaje', 'hash', 'intentos_envio', 'enviado_at', 'alertado_at', 'revision_at', 'emitido_at',
    ];

    /** Lo único que cambia después de emitida: el resultado del envío. */
    private const CAMPOS_DE_ENVIO = [
        'estado', 'sunat_codigo', 'sunat_mensaje', 'hash', 'intentos_envio', 'enviado_at', 'alertado_at', 'revision_at', 'updated_at',
    ];

    protected $fillable = [
        'empresa_id', 'serie_id', 'user_id', 'comprobante_id', 'serie', 'correlativo', 'fecha_emision', 'fecha_inicio_traslado',
        'estado', 'motivo', 'motivo_descripcion', 'modalidad', 'peso_bruto', 'unidad_peso',
        'destinatario_tipo_documento', 'destinatario_numero_documento', 'destinatario_razon_social',
        'transportista_ruc', 'transportista_razon_social',
        'vehiculo_placa', 'conductor_tipo_documento', 'conductor_numero_documento', 'conductor_nombres', 'conductor_apellidos', 'conductor_licencia',
        'partida_ubigeo', 'partida_direccion', 'llegada_ubigeo', 'llegada_direccion',
        'sunat_codigo', 'sunat_mensaje', 'hash', 'intentos_envio', 'enviado_at', 'alertado_at', 'revision_at', 'emitido_at', 'pse_entorno',
    ];

    protected function casts(): array
    {
        return [
            'estado' => EstadoComprobante::class,
            'motivo' => MotivoTraslado::class,
            'modalidad' => ModalidadTraslado::class,
            'fecha_emision' => 'date',
            'fecha_inicio_traslado' => 'date',
            'peso_bruto' => 'decimal:3',
            'enviado_at' => 'datetime',
            'alertado_at' => 'datetime',
            'revision_at' => 'datetime',
            'emitido_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Con número asignado la guía ya existe para SUNAT: solo cambia el resultado del envío
        static::updating(function (GuiaRemision $g) {
            if (static::query()->whereKey($g->getKey())->value('correlativo') === null) {
                return;
            }
            $prohibidos = array_diff(array_keys($g->getDirty()), self::CAMPOS_DE_ENVIO);
            if ($prohibidos !== []) {
                throw new \LogicException('La guía '.$g->numero.' ya fue emitida: no se puede modificar ('.implode(', ', $prohibidos).').');
            }
        });

        static::deleting(function (GuiaRemision $g) {
            if ($g->correlativo !== null) {
                throw new \LogicException('La guía '.$g->numero.' ya fue emitida: no se puede eliminar.');
            }
        });
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function serieRelacion(): BelongsTo
    {
        return $this->belongsTo(Serie::class, 'serie_id');
    }

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(GuiaRemisionItem::class);
    }

    /** "T001-00000012", o el borrador sin número */
    public function getNumeroAttribute(): string
    {
        return $this->correlativo === null
            ? 'Borrador'
            : $this->serie.'-'.str_pad((string) $this->correlativo, 8, '0', STR_PAD_LEFT);
    }

    public function requiereRevision(): bool
    {
        return $this->revision_at !== null;
    }

    public function etiquetaBitacora(): string
    {
        return "guía de remisión {$this->numero}";
    }
}
