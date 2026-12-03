<?php

namespace App\Services\Facturacion\Gior;

use App\Models\Empresa;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Acceso a la API de Gior con las credenciales de cada empresa.
 * El token (JWT) dura 2 minutos: se guarda en caché y se renueva un poco antes de vencer.
 */
class GiorCliente
{
    /** Segundos antes del vencimiento en que ya no se reutiliza el token */
    private const MARGEN_SEGUNDOS = 20;

    public function urlBase(Empresa $empresa): string
    {
        return rtrim($empresa->pse_entorno === 'produccion'
            ? config('facturacion.gior.url_produccion')
            : config('facturacion.gior.url_demo'), '/');
    }

    public function token(Empresa $empresa): string
    {
        if (blank($empresa->pse_usuario) || blank($empresa->pse_password)) {
            throw new GiorException('La empresa no tiene configurado el usuario y la contraseña de Gior.');
        }

        $clave = $this->claveCache($empresa);
        if ($token = Cache::get($clave)) {
            return $token;
        }

        try {
            $http = Http::acceptJson()
                ->timeout(config('facturacion.gior.timeout'))
                ->post($this->urlBase($empresa).'/api/auth/token', [
                    'username' => $empresa->pse_usuario,
                    'password' => $empresa->pse_password,
                ]);
        } catch (ConnectionException $e) {
            throw new GiorException('No se pudo conectar con Gior: '.$e->getMessage(), previous: $e);
        }

        $json = $http->json();
        if (! $http->successful() || blank($json['access_token'] ?? null)) {
            throw GiorException::desdeRespuesta($http->status(), $json, $http->body());
        }

        $this->recordarToken($empresa, $json['access_token'], (int) ($json['expires_in'] ?? 120));

        return $json['access_token'];
    }

    /** Guarda un token hasta poco antes de que venza. */
    public function recordarToken(Empresa $empresa, string $token, int $segundos): void
    {
        Cache::put($this->claveCache($empresa), $token, max(1, $segundos - self::MARGEN_SEGUNDOS));
    }

    /** Descarta el token guardado (p. ej. Gior respondió 401) para pedir uno nuevo la próxima vez. */
    public function olvidarToken(Empresa $empresa): void
    {
        Cache::forget($this->claveCache($empresa));
    }

    /** La clave incluye las credenciales: si la empresa las cambia, el token viejo deja de usarse. */
    private function claveCache(Empresa $empresa): string
    {
        // HMAC con la clave de la app: quien lea la caché no puede adivinar la contraseña por fuerza bruta
        $huella = hash_hmac('sha256', $empresa->pse_entorno.'|'.$empresa->pse_usuario.'|'.$empresa->pse_password, (string) config('app.key'));

        return "gior-token:{$empresa->id}:{$huella}";
    }
}
