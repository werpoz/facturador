<?php

namespace App\Models;

use App\Enums\RegimenTributario;
use App\Models\Concerns\RegistraBitacora;
use Filament\Models\Contracts\HasName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Empresa extends Model implements HasName
{
    use RegistraBitacora;

    protected array $bitacoraOcultar = ['pse_password'];

    protected $fillable = [
        'ruc', 'regimen_tributario', 'bloquear_venta_sin_stock', 'reservar_stock_pedidos', 'razon_social', 'nombre_comercial', 'direccion', 'ubigeo',
        'departamento', 'provincia', 'distrito', 'telefono', 'email', 'logo',
        'pse_proveedor', 'pse_entorno', 'pse_usuario', 'pse_password', 'cuenta_detraccion',
    ];

    protected $hidden = ['pse_password'];

    protected function casts(): array
    {
        return [
            'pse_password' => 'encrypted',
            'regimen_tributario' => RegimenTributario::class,
            'bloquear_venta_sin_stock' => 'boolean',
            'reservar_stock_pedidos' => 'boolean',
        ];
    }

    public function getFilamentName(): string
    {
        return $this->nombre_comercial ?: $this->razon_social;
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('rol')->withTimestamps();
    }

    public function series(): HasMany
    {
        return $this->hasMany(Serie::class);
    }

    public function sucursales(): HasMany
    {
        return $this->hasMany(Sucursal::class);
    }

    /** Sucursal con código de establecimiento 0000 (la domicilio fiscal); se crea con los datos de la empresa si aún no existe. */
    public function sucursalPrincipal(): Sucursal
    {
        return $this->sucursales()->firstOrCreate(
            ['codigo_establecimiento' => '0000'],
            [
                'nombre' => 'Principal',
                'direccion' => $this->direccion,
                'ubigeo' => $this->ubigeo,
                'departamento' => $this->departamento,
                'provincia' => $this->provincia,
                'distrito' => $this->distrito,
            ],
        );
    }

    public function clientes(): HasMany
    {
        return $this->hasMany(Cliente::class);
    }

    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class);
    }

    public function proveedores(): HasMany
    {
        return $this->hasMany(Proveedor::class);
    }

    public function compras(): HasMany
    {
        return $this->hasMany(Compra::class);
    }

    /** Numbered invoices, receipts, notes or dispatch guides: from then on the RUC is fixed. */
    public function tieneDocumentosEmitidos(): bool
    {
        return $this->comprobantes()->withoutGlobalScopes()->whereNotNull('correlativo')->exists()
            || $this->guiasRemision()->withoutGlobalScopes()->whereNotNull('correlativo')->exists();
    }

    /** Value stamped on each document when it gets its number. */
    public function entornoDeEmision(): string
    {
        return $this->usaSimulador() ? 'simulado' : ($this->pse_entorno ?: 'beta');
    }

    /** A document may only be sent to the environment where it got its number. Older rows carry none. */
    public function cambioDeEntorno(?string $emitidoEn): ?string
    {
        $actual = $this->entornoDeEmision();

        return $emitidoEn === null || $emitidoEn === $actual
            ? null
            : "Se numeró en el entorno \"{$emitidoEn}\" y la empresa ahora está en \"{$actual}\". Emite un documento nuevo o vuelve a la configuración anterior.";
    }

    protected static function booted(): void
    {
        static::updating(function (Empresa $e) {
            if ($e->isDirty('ruc') && $e->tieneDocumentosEmitidos()) {
                throw new \LogicException('El RUC no se puede cambiar: la empresa ya tiene documentos emitidos.');
            }
        });

        // La sucursal 0000 es el domicilio fiscal: si cambia la dirección de la empresa, cambia también ahí
        static::updated(function (Empresa $e) {
            $campos = ['direccion', 'ubigeo', 'departamento', 'provincia', 'distrito'];
            if ($e->wasChanged($campos)) {
                $e->sucursales()->where('codigo_establecimiento', '0000')->first()?->update($e->only($campos));
            }
        });

        static::deleting(function (Empresa $e) {
            if ($e->comprobantes()->exists() || $e->ventas()->exists()) {
                throw new \LogicException('Una empresa con comprobantes o ventas no se puede eliminar.');
            }
        });
    }

    public function etiquetaBitacora(): string
    {
        return "los datos de la empresa {$this->ruc}";
    }

    public function movimientosStock(): HasMany
    {
        return $this->hasMany(MovimientoStock::class);
    }

    public function membresias(): HasMany
    {
        return $this->hasMany(Membresia::class);
    }

    public function bitacora(): HasMany
    {
        return $this->hasMany(Bitacora::class);
    }

    /** true si la empresa usa el proveedor de pruebas (nada se envía a SUNAT) */
    public function usaSimulador(): bool
    {
        return ($this->pse_proveedor ?: config('facturacion.proveedor_defecto')) === 'fake';
    }

    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class);
    }

    public function permiteFacturas(): bool
    {
        return ($this->regimen_tributario ?? RegimenTributario::Mype)->permiteFacturas();
    }

    public function comprobantes(): HasMany
    {
        return $this->hasMany(Comprobante::class);
    }

    public function suscripcion(): HasOne
    {
        return $this->hasOne(Suscripcion::class);
    }

    public function pedidos(): HasMany
    {
        return $this->hasMany(Pedido::class);
    }

    public function cotizaciones(): HasMany
    {
        return $this->hasMany(Cotizacion::class);
    }

    public function guiasRemision(): HasMany
    {
        return $this->hasMany(GuiaRemision::class);
    }
}
