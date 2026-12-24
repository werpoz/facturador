<?php

namespace App\Services\Importacion;

use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/** Reads the first sheet of an .xlsx or a .csv into rows keyed by the header names. */
class LectorTabla
{
    public const MAXIMO = 5000;

    /**
     * @param  list<string>  $obligatorias
     * @return array<int, array<string, string>> keyed by the row number in the file
     */
    public function leer(string $ruta, string $extension, array $obligatorias): array
    {
        try {
            $filas = strtolower($extension) === 'xlsx' ? $this->xlsx($ruta) : $this->csv($ruta);
        } catch (Throwable $e) {
            report($e);
            $this->rechazar('No se pudo leer el archivo. Guárdalo como .xlsx o .csv y vuelve a intentar.');
        }

        $cabecera = array_map(fn ($v) => mb_strtolower(trim($v)), array_shift($filas) ?? []);
        if ($faltan = array_diff($obligatorias, $cabecera)) {
            $this->rechazar('Faltan las columnas: '.implode(', ', $faltan).'. Descarga la plantilla.');
        }

        if (count($cabecera) !== count(array_unique($cabecera)) && array_intersect($obligatorias, array_diff_assoc($cabecera, array_unique($cabecera)))) {
            $this->rechazar('Hay columnas repetidas en la primera fila: deja una de cada una.');
        }

        $datos = [];
        foreach ($filas as $i => $fila) {
            if (trim(implode('', $fila)) === '') {
                continue;
            }
            $datos[$i + 2] = array_map('trim', array_combine($cabecera, array_pad(array_slice($fila, 0, count($cabecera)), count($cabecera), '')));
        }

        if ($datos === []) {
            $this->rechazar('El archivo no tiene filas para importar.');
        }
        if (count($datos) > self::MAXIMO) {
            $this->rechazar('El archivo tiene más de '.self::MAXIMO.' filas: divídelo.');
        }

        return $datos;
    }

    private function rechazar(string $mensaje): never
    {
        throw ValidationException::withMessages(['archivo' => $mensaje]);
    }

    private function xlsx(string $ruta): array
    {
        $opciones = new Options;
        $opciones->SHOULD_PRESERVE_EMPTY_ROWS = true; // so that errors name the real row
        $lector = new Reader($opciones);
        $lector->open($ruta);
        $filas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : (string) $v, $fila->toArray());
            }
            break;
        }
        $lector->close();

        return $filas;
    }

    private function csv(string $ruta): array
    {
        $texto = file_get_contents($ruta);
        if (! mb_check_encoding($texto, 'UTF-8')) {
            $texto = mb_convert_encoding($texto, 'UTF-8', 'Windows-1252'); // Excel "CSV" on Windows
        }
        $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto);

        $primera = strtok($texto, "\n") ?: '';
        $separador = substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',';

        $memoria = fopen('php://temp', 'r+');
        fwrite($memoria, $texto);
        rewind($memoria);
        $filas = [];
        while (($fila = fgetcsv($memoria, 0, $separador, '"', '')) !== false) {
            $filas[] = array_map(fn ($v) => (string) $v, $fila);
        }
        fclose($memoria);

        return $filas;
    }
}
