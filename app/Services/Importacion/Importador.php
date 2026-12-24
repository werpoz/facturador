<?php

namespace App\Services\Importacion;

use App\Enums\Permiso;
use App\Models\Empresa;
use App\Support\Permisos;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * All or nothing: with one wrong row nothing is saved, so the file can be fixed and loaded again.
 * Rows that already exist are skipped, never overwritten.
 */
abstract class Importador
{
    private const ERRORES_VISIBLES = 10;

    public function __construct(private LectorTabla $lector) {}

    abstract protected function permiso(): Permiso;

    /** @return list<string> */
    abstract protected function obligatorias(): array;

    /** @return array<string, list<string|int|float>> header plus one example row */
    abstract public function plantilla(): array;

    /** Keys of what the company already has. */
    abstract protected function existentes(Empresa $empresa): array;

    /** Turns a row into model attributes and its key, or adds messages to $errores. */
    abstract protected function preparar(array $fila, array &$errores): ?array;

    abstract protected function crear(Empresa $empresa, array $datos): void;

    /** @return array{creados: int, omitidos: int} */
    public function importar(Empresa $empresa, string $ruta, string $extension): array
    {
        Permisos::exigir($this->permiso(), $empresa);
        $filas = $this->lector->leer($ruta, $extension, $this->obligatorias());

        return DB::transaction(function () use ($empresa, $filas) {
            $vistos = array_fill_keys($this->existentes($empresa), true);
            $errores = [];
            $nuevos = [];
            $omitidos = 0;

            foreach ($filas as $numero => $fila) {
                $deLaFila = [];
                $preparado = $this->preparar($fila, $deLaFila);
                if ($deLaFila) {
                    $errores[] = "Fila {$numero}: ".implode(' ', $deLaFila);

                    continue;
                }
                [$clave, $datos] = $preparado;
                if (isset($vistos[$clave])) {
                    $omitidos++;

                    continue;
                }
                $vistos[$clave] = true;
                $nuevos[] = $datos;
            }

            if ($errores) {
                $resto = count($errores) - self::ERRORES_VISIBLES;
                throw ValidationException::withMessages(['archivo' => [
                    ...array_slice($errores, 0, self::ERRORES_VISIBLES),
                    ...($resto > 0 ? ["… y {$resto} filas más con errores."] : []),
                ]]);
            }

            foreach ($nuevos as $datos) {
                $this->crear($empresa, $datos);
            }

            return ['creados' => count($nuevos), 'omitidos' => $omitidos];
        });
    }

    /** "12,50" and "1,250.00" are both accepted; null if it is not a number. */
    protected function numero(string $valor): ?string
    {
        $valor = str_replace(' ', '', $valor);
        $valor = str_contains($valor, '.') ? str_replace(',', '', $valor) : str_replace(',', '.', $valor);

        return preg_match('/^\d+(\.\d+)?$/', $valor) ? $valor : null;
    }

    protected function largo(array $fila, string $campo, int $maximo, array &$errores): ?string
    {
        $valor = $fila[$campo] ?? '';
        if (mb_strlen($valor) > $maximo) {
            $errores[] = "{$campo} supera los {$maximo} caracteres.";
        }

        return $valor === '' ? null : $valor;
    }
}
