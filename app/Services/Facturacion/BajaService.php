<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoBaja;
use App\Enums\EstadoComprobante;
use App\Enums\Permiso;
use App\Enums\TipoComprobante;
use App\Exceptions\DocumentoNoVerificable;
use App\Jobs\EnviarBajaJob;
use App\Models\Bitacora;
use App\Models\Comprobante;
use App\Models\ComunicacionBaja;
use App\Services\Ventas\AnticipoService;
use App\Support\Permisos;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Anula ante SUNAT un comprobante ya aceptado:
 *  - facturas y sus notas: comunicación de baja (RA);
 *  - boletas: resumen diario (RC) que lleva SOLO esa boleta con estado "anulado", no el resumen del día.
 *
 * SUNAT responde las bajas de forma diferida: se envía una vez y luego se consulta hasta que contesta.
 */
class BajaService
{
    /** Días desde la emisión durante los cuales SUNAT admite la baja. */
    public const PLAZO_DIAS = 7;

    /** Consultas/reintentos antes de rendirse y pedir que alguien lo revise en el panel del PSE. */
    public const MAX_INTENTOS = 40;

    public function __construct(private EmisionService $emision) {}

    /** Por qué este comprobante no se puede dar de baja (null = sí se puede). */
    public function motivoNoPuede(Comprobante $c): ?string
    {
        $c->loadMissing('referencia');

        $esDeFactura = $c->tipo_comprobante === TipoComprobante::Factura
            || ($c->tipo_comprobante->esNota() && $c->referencia?->tipo_comprobante === TipoComprobante::Factura);

        return match (true) {
            $c->correlativo === null => 'Todavía no se emitió.',
            $c->es_anticipo && ($final = app(AnticipoService::class)->usadoEn($c)) !== null => "Este anticipo ya se descontó: anula primero {$final->numero}.",
            $c->tipo_comprobante->esNota() && ! $esDeFactura => 'Las notas de boletas todavía no se pueden anular desde aquí.',
            ! $esDeFactura && $c->tipo_comprobante !== TipoComprobante::Boleta => 'Este tipo de comprobante no admite baja.',
            ! in_array($c->estado, [EstadoComprobante::Aceptado, EstadoComprobante::Observado], true) => 'Solo se puede dar de baja un comprobante aceptado por SUNAT.',
            $c->fecha_emision->diffInDays(today(), true) > self::PLAZO_DIAS => 'Pasaron más de '.self::PLAZO_DIAS.' días desde su emisión: ya no se puede dar de baja. Emite una nota de crédito.',
            $this->bajaActiva($c) !== null => 'Ya tiene una comunicación de baja en curso o aceptada.',
            $this->tieneNotasVigentes($c) => 'Tiene notas de crédito o débito emitidas: la baja las dejaría sin documento al que referirse.',
            default => null,
        };
    }

    /** Facturas y sus notas van por comunicación de baja; las boletas, por un resumen diario que solo lleva esa boleta. */
    public static function tipoPara(Comprobante $c): string
    {
        return $c->tipo_comprobante === TipoComprobante::Boleta ? ComunicacionBaja::TIPO_RESUMEN : ComunicacionBaja::TIPO_BAJA;
    }

    public function bajaActiva(Comprobante $c): ?ComunicacionBaja
    {
        return ComunicacionBaja::query()
            ->where('comprobante_id', $c->id)
            ->whereIn('estado', [EstadoBaja::Pendiente, EstadoBaja::Error, EstadoBaja::Aceptada])
            ->latest('id')
            ->first();
    }

    private function tieneNotasVigentes(Comprobante $c): bool
    {
        return Comprobante::query()
            ->where('comprobante_referencia_id', $c->id)
            ->whereIn('estado', [EstadoComprobante::Pendiente, EstadoComprobante::Error, EstadoComprobante::Aceptado, EstadoComprobante::Observado])
            ->exists();
    }

    public function solicitar(Comprobante $comprobante, string $motivo, ?int $userId = null): ComunicacionBaja
    {
        Permisos::exigir(Permiso::EmitirNotas, $comprobante->empresa, 'Solo un administrador puede dar de baja comprobantes.');

        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 4 || mb_strlen($motivo) > 250) {
            throw ValidationException::withMessages(['motivo' => 'Escribe el motivo de la baja (entre 4 y 250 caracteres).']);
        }

        $anticipos = app(AnticipoService::class);
        $pedidos = $anticipos->pedidosImplicados($comprobante);

        $baja = DB::transaction(function () use ($comprobante, $motivo, $userId, $anticipos, $pedidos) {
            $anticipos->bloquearPedidos($pedidos); // an advance cannot be voided while it is being deducted
            // Con el comprobante bloqueado, dos clics no crean dos bajas
            $c = Comprobante::query()->lockForUpdate()->findOrFail($comprobante->id);

            if ($razon = $this->motivoNoPuede($c)) {
                throw ValidationException::withMessages(['baja' => $razon]);
            }

            $hoy = today();
            $tipo = self::tipoPara($c);
            $secuencia = ComunicacionBaja::query()->where('empresa_id', $c->empresa_id)->where('tipo', $tipo)->whereDate('fecha_generacion', $hoy)->count() + 1;

            return ComunicacionBaja::create([
                'empresa_id' => $c->empresa_id,
                'comprobante_id' => $c->id,
                'tipo' => $tipo,
                'user_id' => $userId,
                'identificador' => sprintf('%s-%s-%05d', $tipo === ComunicacionBaja::TIPO_RESUMEN ? 'RC' : 'RA', $hoy->format('Ymd'), $secuencia),
                'fecha_generacion' => $hoy,
                'motivo' => $motivo,
                'estado' => EstadoBaja::Pendiente,
            ]);
        });

        EnviarBajaJob::dispatch($baja->id)->afterCommit();

        return $baja;
    }

    /**
     * Da un paso: la envía, o consulta su resultado. Devuelve true cuando ya terminó
     * (aceptada, rechazada o abandonada) y false si hay que volver a consultar más tarde.
     */
    public function procesar(ComunicacionBaja $baja): bool
    {
        $baja->refresh();

        if (! $baja->estado->enCurso()) {
            return true;
        }

        $baja->loadMissing(['empresa', 'comprobante']);
        $baja->increment('intentos');
        $provider = $this->emision->provider($baja->empresa);

        if (! $provider instanceof AnulaComprobantes) {
            return $this->terminar($baja, EstadoBaja::Rechazada, 'El proveedor configurado no admite comunicaciones de baja.');
        }

        if ($baja->comprobante->simulado !== $baja->empresa->usaSimulador() || $baja->empresa->cambioDeEntorno($baja->comprobante->pse_entorno)) {
            return $this->terminar($baja, EstadoBaja::Rechazada, 'El comprobante se emitió con otro proveedor que el actual: la baja debe hacerse con el mismo.');
        }

        try {
            $respuesta = $baja->enviado_at ? $provider->consultarBaja($baja) : $provider->solicitarBaja($baja);
        } catch (DocumentoNoVerificable $e) {
            // Reintentar no lo arregla: se corta y, si hace falta, se vuelve a pedir con otro identificador
            return $this->terminar($baja, EstadoBaja::Rechazada, $e->getMessage());
        } catch (Throwable $e) {
            $baja->update(['estado' => EstadoBaja::Error, 'sunat_mensaje' => mb_substr('Error de comunicación: '.$e->getMessage(), 0, 1000)]);

            if ($baja->intentos >= self::MAX_INTENTOS) {
                return $this->terminar($baja, EstadoBaja::Rechazada, 'No se pudo completar tras varios intentos: '.mb_substr($e->getMessage(), 0, 300).' Revísala en el panel del proveedor y vuelve a pedirla si hace falta.');
            }

            throw $e;
        }

        if ($respuesta->enviada && $baja->enviado_at === null) {
            $baja->enviado_at = now();
        }

        return match ($respuesta->estado) {
            EstadoBaja::Aceptada => $this->aceptar($baja, $respuesta->mensaje),
            EstadoBaja::Rechazada => $this->terminar($baja, EstadoBaja::Rechazada, $respuesta->mensaje ?: 'SUNAT rechazó la baja.'),
            default => $this->seguirEsperando($baja, $respuesta->mensaje),
        };
    }

    private function seguirEsperando(ComunicacionBaja $baja, ?string $mensaje): bool
    {
        $baja->fill(['estado' => EstadoBaja::Pendiente, 'sunat_mensaje' => $mensaje])->save();

        if ($baja->intentos >= self::MAX_INTENTOS) {
            return $this->terminar($baja, EstadoBaja::Rechazada, 'SUNAT no respondió a tiempo. Revisa su estado en el panel del proveedor y vuelve a pedirla si hace falta.');
        }

        return false;
    }

    private function aceptar(ComunicacionBaja $baja, ?string $mensaje): bool
    {
        DB::transaction(function () use ($baja, $mensaje) {
            $baja->fill(['estado' => EstadoBaja::Aceptada, 'sunat_mensaje' => $mensaje])->save();

            // Al pasar a Anulado el observador devuelve el stock y reajusta la nota de venta
            $baja->comprobante->update(['estado' => EstadoComprobante::Anulado]);

            // The operation never happened for SUNAT: what was taken at issue leaves the cash register.
            // Collections recorded by hand stay, to be voided by whoever knows what was returned.
            if (! $baja->comprobante->tipo_comprobante->esNota()) {
                $baja->comprobante->venta?->pagos()->whereNull('anulado_at')->whereNull('fecha')->update(['anulado_at' => now()]);
            }

            Bitacora::registrar('anuló', "Dio de baja {$baja->comprobante->numero}: {$baja->motivo}", $baja->comprobante);
        });

        AvisoComprobante::enviar($baja->comprobante->refresh(), "{$baja->comprobante->numero}: baja aceptada", 'SUNAT aceptó la comunicación de baja. El comprobante quedó anulado.', 'success');

        return true;
    }

    private function terminar(ComunicacionBaja $baja, EstadoBaja $estado, string $mensaje): bool
    {
        $baja->fill(['estado' => $estado, 'sunat_mensaje' => mb_substr($mensaje, 0, 1000)])->save();

        AvisoComprobante::enviar($baja->comprobante, "{$baja->comprobante->numero}: la baja no se completó", $mensaje);

        return true;
    }
}
