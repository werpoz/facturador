<?php

namespace App\Services\Comprobantes;

use App\Enums\EstadoComprobante;
use App\Models\Comprobante;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/** How a customer without an account gets a document: a signed link that expires. */
class CompartirComprobante
{
    public const DIAS = 30;

    public function disponible(Comprobante $c): bool
    {
        return $c->correlativo !== null && ! in_array($c->estado, [
            EstadoComprobante::Borrador, EstadoComprobante::Rechazado, EstadoComprobante::Anulado,
        ], true);
    }

    public function enlace(Comprobante $c, string $formato = 'a4', ?Carbon $expira = null): string
    {
        return URL::temporarySignedRoute('comprobantes.publico', $expira ?? now()->addDays(self::DIAS), [
            'comprobante' => $c->id, 'formato' => $formato,
        ]);
    }

    public function mensaje(Comprobante $c): string
    {
        return "Hola, te enviamos tu {$c->tipo_comprobante->getLabel()} {$c->numero} de {$c->empresa->getFilamentName()}: {$this->enlace($c)}";
    }

    /** wa.me link with the message; without a usable phone WhatsApp lets the sender pick the contact. */
    public function whatsapp(Comprobante $c): string
    {
        $telefono = preg_replace('/\D/', '', (string) $c->cliente?->telefono);
        if (strlen($telefono) === 9 && str_starts_with($telefono, '9')) {
            $telefono = "51{$telefono}"; // Peruvian mobile without country code
        }
        if (strlen($telefono) < 11) {
            $telefono = '';
        }

        return "https://wa.me/{$telefono}?text=".rawurlencode($this->mensaje($c));
    }
}
