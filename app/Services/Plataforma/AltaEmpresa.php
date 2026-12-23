<?php

namespace App\Services\Plataforma;

use App\Enums\TipoComprobante;
use App\Enums\TipoDocumentoIdentidad;
use App\Models\Empresa;
use Illuminate\Support\Facades\DB;

/** Creates a company ready to issue: default series and the generic customer. */
class AltaEmpresa
{
    public function crear(array $datos): Empresa
    {
        return DB::transaction(function () use ($datos) {
            $empresa = Empresa::create($datos);

            // Series por defecto para empezar a facturar de inmediato
            foreach ([
                [TipoComprobante::Factura, 'F001'],
                [TipoComprobante::Boleta, 'B001'],
                [TipoComprobante::NotaCredito, 'FC01'],
                [TipoComprobante::NotaCredito, 'BC01'],
                [TipoComprobante::NotaDebito, 'FD01'],
                [TipoComprobante::NotaDebito, 'BD01'],
                [TipoComprobante::Guia, 'T001'],
            ] as [$tipo, $serie]) {
                if (str_starts_with($serie, 'F') && ! $empresa->permiteFacturas()) {
                    continue; // Nuevo RUS: solo boletas
                }
                $empresa->series()->create(['tipo_comprobante' => $tipo, 'serie' => $serie]);
            }

            // Cliente genérico para boletas menores a S/ 700
            $empresa->clientes()->create([
                'tipo_documento' => TipoDocumentoIdentidad::SinDocumento,
                'numero_documento' => '00000000',
                'razon_social' => 'CLIENTES VARIOS',
            ]);

            return $empresa;
        });
    }
}
