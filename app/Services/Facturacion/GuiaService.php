<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoComprobante;
use App\Enums\ModalidadTraslado;
use App\Enums\Permiso;
use App\Enums\TipoComprobante;
use App\Exceptions\DocumentoNoVerificable;
use App\Jobs\EnviarGuiaJob;
use App\Models\Bitacora;
use App\Models\Comprobante;
use App\Models\GuiaRemision;
use App\Services\Plataforma\ControlPlan;
use App\Support\Permisos;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Emisión de guías de remisión remitente: valida, numera y sigue el envío hasta que SUNAT responda. */
class GuiaService
{
    public const MAX_INTENTOS = 40;

    public function __construct(private EmisionService $emision) {}

    /** Valida, asigna número y manda la guía a la cola de envío. También sirve para "Reintentar". */
    public function emitir(GuiaRemision $guia): GuiaRemision
    {
        $mensaje = 'Tu usuario no tiene permiso para emitir guías de remisión.';
        if ($guia->correlativo === null) {
            Permisos::exigir(Permiso::EmitirVentas, $guia->empresa, $mensaje);
        } elseif (! Permisos::puedePorRol(Permiso::EmitirVentas, $guia->empresa)) {
            throw ValidationException::withMessages(['permiso' => $mensaje]);
        }

        $emitida = DB::transaction(function () use ($guia) {
            app(ControlPlan::class)->bloquear($guia->empresa_id); // primero: ver ControlPlan::bloquear

            /** @var GuiaRemision $g */
            $g = GuiaRemision::query()->lockForUpdate()->findOrFail($guia->id);

            if (! $g->estado->puedeEnviarse()) {
                throw ValidationException::withMessages(['estado' => "La guía está en estado {$g->estado->getLabel()} y no puede enviarse."]);
            }

            $primeraVez = $g->correlativo === null;
            if (! $primeraVez) {
                $g->forceFill(['intentos_envio' => 0, 'revision_at' => null]);
            }

            if ($primeraVez) {
                app(ControlPlan::class)->exigirPuedeEmitir($g->empresa);
            }
            $this->validar($g->loadMissing(['items', 'empresa', 'serieRelacion']));
            $this->validarConexion($g);

            if ($primeraVez) {
                $g->forceFill(['correlativo' => $g->serieRelacion->siguienteCorrelativo(), 'emitido_at' => now(), 'pse_entorno' => $g->empresa->entornoDeEmision()]);
            }

            $g->estado = EstadoComprobante::Pendiente;
            $g->save();

            return $g;
        }, attempts: 3);

        ControlPlan::olvidar();

        Bitacora::registrar('emitió', 'Emitió la guía de remisión '.$emitida->numero, $emitida);

        EnviarGuiaJob::dispatch($emitida->id)->afterCommit();

        return $guia->refresh();
    }

    /** @throws ValidationException */
    public function validar(GuiaRemision $g): void
    {
        $errores = [];

        if ($g->serieRelacion->tipo_comprobante !== TipoComprobante::Guia) {
            $errores['serie_id'] = 'La serie no es de guías de remisión.';
        } elseif (! $g->serieRelacion->activo && ! $g->correlativo) {
            $errores['serie_id'] = "La serie {$g->serie} está desactivada.";
        }

        if ($g->comprobante_id) {
            $c = Comprobante::query()->find($g->comprobante_id);
            if (! $c || $c->empresa_id !== $g->empresa_id || $c->correlativo === null || $c->tipo_comprobante->esNota()) {
                $errores['comprobante_id'] = 'El comprobante vinculado debe ser una factura o boleta emitida de esta empresa.';
            }
        }

        if ($g->items->isEmpty()) {
            $errores['items'] = 'La guía debe llevar al menos un ítem.';
        }
        if ((float) $g->peso_bruto <= 0) {
            $errores['peso_bruto'] = 'Indica el peso bruto total de la carga.';
        }

        if ($g->motivo->pideDescripcion() && blank($g->motivo_descripcion)) {
            $errores['motivo_descripcion'] = 'Describe el motivo del traslado.';
        }

        $tipoDoc = $g->destinatario_tipo_documento;
        $numero = (string) $g->destinatario_numero_documento;
        if (($tipoDoc === '6' && ! preg_match('/^\d{11}$/', $numero)) || ($tipoDoc === '1' && ! preg_match('/^\d{8}$/', $numero))) {
            $errores['destinatario_numero_documento'] = 'El documento del destinatario no tiene el formato correcto.';
        }

        foreach (['partida' => 'de partida', 'llegada' => 'de llegada'] as $punto => $texto) {
            if (! preg_match('/^\d{6}$/', (string) $g->{$punto.'_ubigeo'})) {
                $errores[$punto.'_ubigeo'] = "El ubigeo {$texto} debe tener 6 dígitos.";
            }
            if (blank($g->{$punto.'_direccion'})) {
                $errores[$punto.'_direccion'] = "Indica la dirección {$texto}.";
            }
        }

        if ($g->modalidad === ModalidadTraslado::Privado) {
            foreach (['vehiculo_placa' => 'la placa del vehículo', 'conductor_numero_documento' => 'el documento del conductor', 'conductor_nombres' => 'los nombres del conductor', 'conductor_apellidos' => 'los apellidos del conductor', 'conductor_licencia' => 'la licencia de conducir'] as $campo => $texto) {
                if (blank($g->{$campo})) {
                    $errores[$campo] = "Indica {$texto}.";
                }
            }
        } elseif (! preg_match('/^\d{11}$/', (string) $g->transportista_ruc) || blank($g->transportista_razon_social)) {
            $errores['transportista_ruc'] = 'Indica el RUC y el nombre de la empresa de transporte.';
        }

        if ($g->fecha_emision->isAfter(today())) {
            $errores['fecha_emision'] = 'La fecha de emisión no puede ser futura.';
        } elseif ($g->fecha_inicio_traslado->lt($g->fecha_emision)) {
            $errores['fecha_inicio_traslado'] = 'El traslado no puede empezar antes de la fecha de emisión.';
        }

        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
    }

    private function validarConexion(GuiaRemision $g): void
    {
        $empresa = $g->empresa;

        if ($empresa->usaSimulador()) {
            if (! config('facturacion.permitir_simulador')) {
                throw ValidationException::withMessages(['pse' => 'La empresa no tiene configurada la conexión con el PSE. Configúrala en "Datos de la empresa" antes de emitir.']);
            }

            return;
        }

        // Same rule as invoices: test documents must be deleted before issuing for real
        if ($g->correlativo === null && $this->emision->pruebasImpidenEmitir($empresa)) {
            throw ValidationException::withMessages(['pse' => 'Esta empresa todavía tiene documentos de prueba. Bórralos en "Datos de la empresa" antes de emitir guías reales.']);
        }

        if (! $this->emision->provider($empresa) instanceof EmiteGuias) {
            throw ValidationException::withMessages(['pse' => 'El proveedor configurado no emite guías de remisión.']);
        }
    }

    /**
     * Da un paso: la envía, o consulta su resultado. Devuelve true cuando ya terminó
     * (aceptada, rechazada o a revisión) y false si hay que volver a consultar más tarde.
     */
    public function procesar(GuiaRemision $guia): bool
    {
        $guia->refresh();

        if (! in_array($guia->estado, [EstadoComprobante::Pendiente, EstadoComprobante::Error], true) || $guia->revision_at !== null) {
            return true;
        }

        $guia->loadMissing(['empresa', 'items']);
        $guia->increment('intentos_envio');
        $provider = $this->emision->provider($guia->empresa);

        if (! $provider instanceof EmiteGuias) {
            return $this->pedirRevision($guia, 'El proveedor configurado no emite guías de remisión.');
        }

        if ($motivo = $guia->empresa->cambioDeEntorno($guia->pse_entorno)) {
            return $this->pedirRevision($guia, $motivo);
        }

        try {
            $respuesta = $guia->enviado_at ? $provider->consultarGuia($guia) : $provider->enviarGuia($guia);
        } catch (DocumentoNoVerificable $e) {
            return $this->pedirRevision($guia, $e->getMessage());
        } catch (Throwable $e) {
            $guia->update(['estado' => EstadoComprobante::Error, 'sunat_mensaje' => mb_substr('Error de comunicación: '.$e->getMessage(), 0, 1000)]);

            if ($guia->intentos_envio >= self::MAX_INTENTOS) {
                return $this->pedirRevision($guia, 'Falló '.$guia->intentos_envio.' veces: '.mb_substr($e->getMessage(), 0, 300));
            }

            throw $e;
        }

        if ($respuesta->enviada && $guia->enviado_at === null) {
            $guia->enviado_at = now();
        }
        if ($respuesta->hash && blank($guia->hash)) {
            $guia->hash = $respuesta->hash;
        }

        return match ($respuesta->estado) {
            EstadoComprobante::Aceptado, EstadoComprobante::Observado => $this->cerrar($guia, $respuesta, 'aceptada', 'SUNAT aceptó la guía.', 'success'),
            EstadoComprobante::Rechazado => $this->cerrar($guia, $respuesta, 'rechazada', ($respuesta->mensaje ?: 'Sin detalle.').' Corrígela con una guía nueva.', 'danger'),
            default => $this->seguirEsperando($guia, $respuesta),
        };
    }

    private function seguirEsperando(GuiaRemision $guia, RespuestaGuia $respuesta): bool
    {
        $guia->fill(['estado' => EstadoComprobante::Pendiente, 'sunat_mensaje' => mb_substr((string) $respuesta->mensaje, 0, 1000)])->save();

        if ($guia->intentos_envio >= self::MAX_INTENTOS) {
            return $this->pedirRevision($guia, 'SUNAT no respondió a tiempo.');
        }

        return false;
    }

    private function cerrar(GuiaRemision $guia, RespuestaGuia $respuesta, string $resultado, string $aviso, string $color): bool
    {
        $guia->fill([
            'estado' => $respuesta->estado,
            'sunat_codigo' => $respuesta->codigo,
            'sunat_mensaje' => mb_substr((string) $respuesta->mensaje, 0, 1000),
        ])->save();

        AvisoComprobante::enviarGuia($guia, "{$guia->numero}: {$resultado}", $aviso, $color);

        return true;
    }

    /** Deja de reintentar solo: queda en Error con el motivo a la vista y se avisa una única vez. */
    private function pedirRevision(GuiaRemision $guia, string $motivo): bool
    {
        if ($guia->revision_at === null) {
            $guia->update([
                'estado' => EstadoComprobante::Error,
                'sunat_mensaje' => mb_substr('Requiere revisión: '.$motivo, 0, 1000),
                'revision_at' => now(),
            ]);

            AvisoComprobante::enviarGuia($guia, "{$guia->numero}: requiere revisión", $motivo.' Revísala y pulsa «Reintentar».');
        }

        return true;
    }
}
