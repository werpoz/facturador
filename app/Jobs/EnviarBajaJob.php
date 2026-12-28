<?php

namespace App\Jobs;

use App\Models\ComunicacionBaja;
use App\Services\Facturacion\BajaService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Envía una comunicación de baja y luego consulta cada minuto hasta que SUNAT responda. */
class EnviarBajaJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = BajaService::MAX_INTENTOS + 5;

    /** Above four provider calls (token, sign, send, status) and below the queue's retry_after */
    public int $timeout = 150;

    public int $uniqueFor = 30;

    public function __construct(public int $bajaId) {}

    public function backoff(): array
    {
        return [30, 120, 300, 900];
    }

    public function uniqueId(): string
    {
        return (string) $this->bajaId;
    }

    public function handle(BajaService $servicio): void
    {
        $baja = ComunicacionBaja::find($this->bajaId);

        if ($baja && ! $servicio->procesar($baja)) {
            $this->release(60); // SUNAT aún no responde: se vuelve a preguntar en un minuto
        }
    }
}
