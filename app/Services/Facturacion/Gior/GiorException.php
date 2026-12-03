<?php

namespace App\Services\Facturacion\Gior;

use RuntimeException;

/** Error al hablar con Gior. El mensaje ya viene listo para mostrarlo al usuario. */
class GiorException extends RuntimeException
{
    /** Arma el mensaje con el formato de error estándar de Gior: {status, title, errors[]} */
    public static function desdeRespuesta(int $status, mixed $json, string $cuerpo): self
    {
        if (is_array($json) && (isset($json['title']) || isset($json['errors']))) {
            $detalle = implode(' ', array_filter((array) ($json['errors'] ?? [])));

            return new self(trim(($json['title'] ?? 'Error de Gior').' '.$detalle)." (HTTP {$status})");
        }

        return new self("Respuesta no válida de Gior (HTTP {$status}): ".mb_substr($cuerpo, 0, 300));
    }
}
