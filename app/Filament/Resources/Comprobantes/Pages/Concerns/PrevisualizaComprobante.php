<?php

namespace App\Filament\Resources\Comprobantes\Pages\Concerns;

use App\Enums\EstadoComprobante;
use App\Filament\Resources\Comprobantes\Schemas\ComprobanteForm;
use App\Http\Controllers\ImprimirComprobanteController;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\Cuota;
use App\Services\Facturacion\CalculadoraTotales;
use App\Services\Facturacion\DetraccionService;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/** Shows the document as it would print, built from what is on screen. Nothing is saved. */
trait PrevisualizaComprobante
{
    public function vistaPreviaAction(): Action
    {
        return Action::make('vistaPrevia')
            ->label('Vista previa')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            // Building the sheet here too makes a refused line show its error instead of breaking the modal
            ->mountUsing(function () {
                $this->form->validate();
                $this->htmlVistaPrevia();
            })
            ->slideOver()
            ->modalWidth(Width::FiveExtraLarge)
            ->modalHeading('Vista previa')
            ->modalContent(fn () => view('filament.comprobantes.vista-previa', ['html' => $this->htmlVistaPrevia()]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Seguir editando');
    }

    private function htmlVistaPrevia(): string
    {
        $data = $this->form->getRawState();
        $empresa = Filament::getTenant();
        $calculadora = app(CalculadoraTotales::class);

        // Every related record is looked up inside the current company: the ids come from the browser
        $serie = $empresa->series()->with('sucursal')->findOrFail($data['serie_id']);

        // Same figures that saving would produce. Locked quote lines are never rewritten, so they keep theirs
        $locked = ! ComprobanteForm::precioLibre() && $this->record?->tienePreciosPactados();
        $items = collect($data['items'])->values()->map(fn (array $item) => new ComprobanteItem(array_merge(
            $item,
            $locked
                ? $calculadora->calcularItem($item['cantidad'], $item['precio_unitario'], $item['tipo_afectacion_igv'])
                : ComprobanteForm::calcularItem($item),
        )));

        $totales = $calculadora->calcularTotales($items->map(fn (ComprobanteItem $item) => [
            'tipo_afectacion_igv' => $item->tipo_afectacion_igv,
            'valor_venta' => $item->valor_venta,
            'igv' => $item->igv,
            'total' => $item->total,
        ])->all());
        $anticipos = $this->record?->anticiposAplicados()->with('anticipo')->get() ?? collect();
        foreach ($anticipos as $a) {
            $campo = ['10' => 'op_gravadas', '20' => 'op_exoneradas', '30' => 'op_inafectas'][$a->tipo_afectacion_igv->value];
            foreach ([$campo => $a->valor, 'igv' => $a->igv, 'total' => $a->total] as $clave => $menos) {
                $totales[$clave] = (string) BigDecimal::of($totales[$clave])->minus($menos)->toScale(2);
            }
        }

        $cuotas = $data['forma_pago'] === 'Credito'
            ? collect($data['cuotas'] ?? [])->map(fn (array $cuota) => new Cuota($cuota))->sortBy('fecha')->values()
            : collect();

        $comprobante = new Comprobante([
            'tipo_comprobante' => $serie->tipo_comprobante,
            'serie' => $serie->serie,
            'fecha_emision' => $data['fecha_emision'],
            'fecha_vencimiento' => $data['forma_pago'] === 'Credito' ? $cuotas->last()?->fecha : null,
            'moneda' => $data['moneda'],
            'forma_pago' => $data['forma_pago'],
            'motivo_descripcion' => $data['motivo_descripcion'] ?? null,
            'observaciones' => $data['observaciones'] ?? null,
            'estado' => EstadoComprobante::Borrador,
            'es_anticipo' => (bool) $this->record?->es_anticipo,
            'tipo_cambio' => $data['tipo_cambio'] ?? null,
            'empresa_id' => $empresa->id,
            'sujeto_detraccion' => (bool) ($data['sujeto_detraccion'] ?? false),
            'detraccion_codigo' => $data['detraccion_codigo'] ?? null,
            'detraccion_omitida_motivo' => $data['detraccion_omitida_motivo'] ?? null,
        ] + $totales);

        $comprobante->setRelation('empresa', $empresa);
        $comprobante->setRelation('cliente', $empresa->clientes()->findOrFail($data['cliente_id']));
        $comprobante->setRelation('serieRelacion', $serie);
        $comprobante->setRelation('items', $items);
        $comprobante->setRelation('anticiposAplicados', $anticipos);
        $comprobante->setRelation('cuotas', $cuotas);
        $comprobante->setRelation('referencia', $serie->tipo_comprobante->esNota()
            ? $empresa->comprobantes()->find($data['comprobante_referencia_id'] ?? null)
            : null);

        $comprobante->fill(app(DetraccionService::class)->calcular($comprobante, $items));

        return ImprimirComprobanteController::hoja($comprobante, 'a4', null)->render();
    }
}
