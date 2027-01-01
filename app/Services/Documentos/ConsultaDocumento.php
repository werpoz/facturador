<?php

namespace App\Services\Documentos;

use App\Enums\TipoDocumentoIdentidad;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * DNI and RUC lookup through json.pe (https://docs.json.pe/).
 * It is an aid to fill forms: whatever it returns can still be edited by hand.
 */
class ConsultaDocumento
{
    public static function disponible(?TipoDocumentoIdentidad $tipo): bool
    {
        return filled(config('services.jsonpe.token'))
            && in_array($tipo, [TipoDocumentoIdentidad::Dni, TipoDocumentoIdentidad::Ruc], true);
    }

    /**
     * @return array{nombre:string, direccion:?string, direccion_completa:?string, ubigeo:?string, departamento:?string, provincia:?string, distrito:?string, aviso:?string}
     *
     * @throws RuntimeException with a message for the user
     */
    public function consultar(TipoDocumentoIdentidad $tipo, string $numero): array
    {
        $numero = trim($numero);
        $esRuc = $tipo === TipoDocumentoIdentidad::Ruc;

        if (! preg_match($esRuc ? '/^\d{11}$/' : '/^\d{8}$/', $numero)) {
            throw new RuntimeException($esRuc ? 'El RUC tiene 11 dígitos.' : 'El DNI tiene 8 dígitos.');
        }

        try {
            $respuesta = Http::withToken((string) config('services.jsonpe.token'))
                ->acceptJson()->timeout(8)
                ->post(rtrim((string) config('services.jsonpe.url'), '/').($esRuc ? '/ruc' : '/dni'), [$esRuc ? 'ruc' : 'dni' => $numero]);
        } catch (ConnectionException) {
            throw new RuntimeException('El servicio de consulta no responde. Escribe los datos a mano.');
        }

        $datos = $respuesta->json('data');

        // The provider also answers 404 when the token is wrong
        if ($respuesta->status() === 404) {
            throw new RuntimeException('No se encontraron datos. Revisa el número; si es correcto, revisa el token de la consulta.');
        }
        if (! $respuesta->successful() || $respuesta->json('success') !== true || ! is_array($datos)) {
            throw new RuntimeException('El servicio de consulta falló ('.$respuesta->status().'). Escribe los datos a mano.');
        }

        $apellidosYNombres = trim(implode(' ', array_filter([$datos['apellido_paterno'] ?? null, $datos['apellido_materno'] ?? null, $datos['nombres'] ?? null])));
        $nombre = $esRuc ? ($datos['nombre_o_razon_social'] ?? '') : ($apellidosYNombres ?: ($datos['nombre_completo'] ?? ''));

        if (blank($nombre)) {
            throw new RuntimeException('El servicio no devolvió el nombre. Escribe los datos a mano.');
        }

        $campo = fn (string $clave) => filled($datos[$clave] ?? null) && is_string($datos[$clave]) ? $datos[$clave] : null;

        $avisos = array_filter([
            $esRuc && ($datos['estado'] ?? 'ACTIVO') !== 'ACTIVO' ? 'estado '.$datos['estado'] : null,
            $esRuc && ($datos['condicion'] ?? 'HABIDO') !== 'HABIDO' ? 'condición '.$datos['condicion'] : null,
        ]);

        return [
            'nombre' => $nombre,
            'direccion' => $campo('direccion'),
            'direccion_completa' => $campo('direccion_completa') ?? $campo('direccion'),
            'ubigeo' => $campo('ubigeo_sunat'),
            'departamento' => $campo('departamento'),
            'provincia' => $campo('provincia'),
            'distrito' => $campo('distrito'),
            'aviso' => $avisos ? 'SUNAT lo reporta con '.implode(' y ', $avisos).'.' : null,
        ];
    }
}
