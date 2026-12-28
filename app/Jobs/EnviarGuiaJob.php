<?php

namespace App\Jobs;

use App\Models\GuiaRemision;
use App\Services\Facturacion\GuiaService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Envía una guía de remisión y luego consulta hasta que SUNAT responda. */
class EnviarGuiaJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = GuiaService::MAX_INTENTOS + 5;

    /** Above four provider calls (token, sign, send, status) and below the queue's retry_after */
    public int $timeout = 150;

    public int $uniqueFor = 30;

    public function __construct(public int $guiaId) {}

    public function backoff(): array
    {
        return [30, 120, 300, 900];
    }

    public function uniqueId(): string
    {
        return (string) $this->guiaId;
    }

    public function handle(GuiaService $servicio): void
    {
        $guia = GuiaRemision::find($this->guiaId);

        if ($guia && ! $servicio->procesar($guia)) {
            $this->release(60); // SUNAT aún no responde: se vuelve a preguntar en un minuto
        }
    }
}
