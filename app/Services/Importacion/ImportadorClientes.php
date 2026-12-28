<?php

namespace App\Services\Importacion;

use App\Enums\Permiso;
use App\Enums\TipoDocumentoIdentidad;
use App\Models\Cliente;
use App\Models\Empresa;

class ImportadorClientes extends Importador
{
    protected function permiso(): Permiso
    {
        return Permiso::GestionarClientes;
    }

    protected function obligatorias(): array
    {
        return ['numero_documento', 'razon_social'];
    }

    public function plantilla(): array
    {
        return [
            'cabecera' => ['tipo_documento', 'numero_documento', 'razon_social', 'direccion', 'email', 'telefono'],
            'ejemplo' => ['DNI', '12345678', 'Ana Torres (borra esta fila)', '', 'ana@correo.pe', '987654321'],
        ];
    }

    protected function existentes(Empresa $empresa): array
    {
        return $empresa->clientes()->get(['tipo_documento', 'numero_documento'])
            ->map(fn (Cliente $c) => "{$c->tipo_documento->value}:{$c->numero_documento}")->all();
    }

    protected function preparar(array $fila, array &$errores): ?array
    {
        $numero = mb_strtoupper($fila['numero_documento'] ?? '');
        $tipo = match (mb_strtoupper($fila['tipo_documento'] ?? '')) {
            '' => match (strlen($numero)) {
                8 => TipoDocumentoIdentidad::Dni, 11 => TipoDocumentoIdentidad::Ruc, default => null
            },
            'DNI' => TipoDocumentoIdentidad::Dni,
            'RUC' => TipoDocumentoIdentidad::Ruc,
            'CE' => TipoDocumentoIdentidad::CarnetExtranjeria,
            'PASAPORTE' => TipoDocumentoIdentidad::Pasaporte,
            default => null,
        };

        // Excel stores a DNI typed as a number without its leading zeros
        if ($tipo === TipoDocumentoIdentidad::Dni && ctype_digit($numero) && strlen($numero) >= 6) {
            $numero = str_pad($numero, 8, '0', STR_PAD_LEFT);
        }

        if ($tipo === null) {
            $errores[] = 'tipo_documento debe ser DNI, RUC, CE o PASAPORTE.';
        } elseif ($numero === '' || mb_strlen($numero) > 15) {
            $errores[] = 'numero_documento está vacío o es demasiado largo.';
        } elseif ($tipo->longitud() && (! ctype_digit($numero) || strlen($numero) !== $tipo->longitud())) {
            $errores[] = "El {$fila['tipo_documento']} debe tener {$tipo->longitud()} dígitos.";
        }

        $nombre = $this->largo($fila, 'razon_social', 255, $errores);
        if ($nombre === null) {
            $errores[] = 'Falta la razón social o el nombre.';
        }
        $direccion = $this->largo($fila, 'direccion', 255, $errores);
        $telefono = $this->largo($fila, 'telefono', 30, $errores);
        $email = $this->largo($fila, 'email', 255, $errores);
        if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errores[] = 'El correo no es válido.';
        }

        if ($errores) {
            return null;
        }

        return ["{$tipo->value}:{$numero}", [
            'tipo_documento' => $tipo,
            'numero_documento' => $numero,
            'razon_social' => $nombre,
            'direccion' => $direccion,
            'email' => $email,
            'telefono' => $telefono,
        ]];
    }

    protected function crear(Empresa $empresa, array $datos): void
    {
        $empresa->clientes()->create($datos);
    }
}
