<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/** Billing reminder to a company's administrators. */
class AvisoCobro extends Notification
{
    public function __construct(
        public string $etapa, // por_vencer | hoy | vencida
        public string $empresa,
        public Carbon $vence,
        public string $url,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $fecha = $this->vence->format('d/m/Y');
        [$asunto, $linea] = match ($this->etapa) {
            'por_vencer' => ["Tu suscripción vence el {$fecha}", "La suscripción de {$this->empresa} vence el {$fecha}."],
            'hoy' => ['Tu suscripción vence hoy', "La suscripción de {$this->empresa} vence hoy."],
            default => ['Tu suscripción venció', "La suscripción de {$this->empresa} venció el {$fecha} y quedó en solo lectura: puedes consultar, pero no registrar ventas."],
        };

        return (new MailMessage)
            ->subject($asunto)
            ->greeting("Hola, {$notifiable->name}")
            ->line($linea)
            ->line('Regulariza el pago para seguir trabajando sin interrupciones.')
            ->action('Ingresar', $this->url);
    }
}
