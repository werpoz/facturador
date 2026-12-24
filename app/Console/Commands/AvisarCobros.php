<?php

namespace App\Console\Commands;

use App\Models\Suscripcion;
use App\Notifications\AvisoCobro;
use App\Services\Plataforma\ControlPlan;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use Throwable;

/** Emails a company's administrators before, on and after the expiry date, once per stage. */
class AvisarCobros extends Command
{
    protected $signature = 'facturacion:avisar-cobros';

    protected $description = 'Envía los avisos de vencimiento de las suscripciones';

    /** An expiry older than this is no longer news, e.g. on the first run. */
    private const DIAS_VENCIDA = 7;

    public function handle(): int
    {
        $enviados = 0;
        $url = Filament::getPanel('admin')->getLoginUrl();

        Suscripcion::query()->with('empresa')->orderBy('id')->each(function (Suscripcion $s) use (&$enviados, $url) {
            $dias = (int) today()->diffInDays($s->vence);
            $etapa = match (true) {
                $dias > ControlPlan::AVISO_DIAS, $dias < -self::DIAS_VENCIDA => null,
                $dias > 0 => 'por_vencer',
                $dias === 0 => 'hoy',
                default => 'vencida',
            };
            $clave = "{$s->vence->toDateString()}:{$etapa}";

            if ($etapa === null || $s->aviso_cobro === $clave || $s->empresa->suspendida_motivo !== null) {
                return;
            }

            $admins = $s->empresa->users()->where('es_superadmin', false)->wherePivot('rol', 'admin')->get();
            try {
                Notification::send($admins, new AvisoCobro($etapa, $s->empresa->getFilamentName(), $s->vence, $url));
            } catch (Throwable $e) {
                report($e); // not marked as sent: tried again on the next run

                return;
            }

            $s->forceFill(['aviso_cobro' => $clave])->saveQuietly();
            $enviados += $admins->count();
        });

        $this->info("Avisos de cobro enviados: {$enviados}");

        return self::SUCCESS;
    }
}
