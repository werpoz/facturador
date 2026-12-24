<?php

namespace App\Notifications;

use App\Models\Comprobante;
use App\Services\Facturacion\Providers\GiorProvider;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

/** The document for the customer: a link to see and print it, plus the XML and CDR when they exist. */
class EnvioComprobante extends Notification
{
    public function __construct(public Comprobante $comprobante, public string $url) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $c = $this->comprobante;
        $empresa = $c->empresa->getFilamentName();
        $documento = "{$c->tipo_comprobante->getLabel()} {$c->numero}";

        $correo = (new MailMessage)
            ->subject("{$documento} de {$empresa}")
            ->greeting('Hola')
            ->line("Te enviamos tu {$documento}, emitida por {$empresa}.")
            ->action('Ver e imprimir', $this->url)
            ->line('Desde esa página puedes imprimirla o guardarla como PDF.')
            ->salutation($empresa);

        if (filled($c->empresa->email)) {
            $correo->replyTo($c->empresa->email, $empresa);
        }

        foreach (['xml', 'cdr'] as $tipo) {
            $ruta = GiorProvider::ruta($c, $tipo);
            if (Storage::disk('local')->exists($ruta)) {
                $correo->attach(Storage::disk('local')->path($ruta), ['mime' => 'application/xml']);
            }
        }

        return $correo;
    }
}
