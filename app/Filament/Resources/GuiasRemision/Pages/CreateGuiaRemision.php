<?php

namespace App\Filament\Resources\GuiasRemision\Pages;

use App\Enums\EstadoComprobante;
use App\Enums\ModalidadTraslado;
use App\Enums\MotivoTraslado;
use App\Filament\Resources\GuiasRemision\GuiaRemisionResource;
use App\Filament\Resources\GuiasRemision\Schemas\GuiaRemisionForm;
use App\Models\Comprobante;
use App\Models\GuiaRemision;
use App\Services\Facturacion\GuiaService;
use App\Services\Plataforma\ControlPlan;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateGuiaRemision extends CreateRecord
{
    protected static string $resource = GuiaRemisionResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return 'Nueva guía de remisión';
    }

    /** Con ?comprobante=ID la guía parte de una factura o boleta ya emitida. */
    protected function fillForm(): void
    {
        $this->form->fill($this->datosIniciales());
    }

    private function datosIniciales(): array
    {
        $empresa = Filament::getTenant();
        $datos = [
            'fecha_emision' => today()->toDateString(),
            'fecha_inicio_traslado' => today()->toDateString(),
            'motivo' => MotivoTraslado::Venta->value,
            'modalidad' => ModalidadTraslado::Privado->value,
            'unidad_peso' => 'KGM',
        ];

        $serie = $empresa->series()->where('tipo_comprobante', '09')->where('activo', true)->orderBy('id')->first();
        if ($serie) {
            $datos['serie_id'] = $serie->id;
            $datos += GuiaRemisionForm::partidaDe($serie);
        }

        $comprobante = request()->integer('comprobante')
            ? Comprobante::query()->where('empresa_id', $empresa->id)->with('items')->find(request()->integer('comprobante'))
            : null;

        if ($comprobante && $comprobante->correlativo) {
            $cliente = $comprobante->datosCliente();
            $datos += [
                'comprobante_id' => $comprobante->id,
                'destinatario_tipo_documento' => (string) ($cliente['tipo']->value ?? $cliente['tipo']),
                'destinatario_numero_documento' => $cliente['numero'],
                'destinatario_razon_social' => $cliente['nombre'],
                'llegada_direccion' => $cliente['direccion'],
                'items' => $comprobante->items->map(fn ($i) => [
                    'producto_id' => $i->producto_id,
                    'codigo' => $i->codigo,
                    'descripcion' => $i->descripcion,
                    'unidad_medida' => $i->unidad_medida,
                    'cantidad' => (float) $i->cantidad,
                ])->all(),
            ];
        }

        return $datos;
    }

    /** Se crea y se emite en un solo paso: si no valida, no queda nada guardado ni gasta número. */
    protected function handleRecordCreation(array $data): Model
    {
        $empresa = Filament::getTenant();
        $items = $data['items'] ?? [];
        unset($data['items']);

        try {
            return DB::transaction(function () use ($empresa, $data, $items) {
                app(ControlPlan::class)->bloquear($empresa->id); // primero: ver ControlPlan::bloquear

                $serie = $empresa->series()->findOrFail($data['serie_id']);

                /** @var GuiaRemision $guia */
                $guia = $empresa->guiasRemision()->create($data + [
                    'serie' => $serie->serie,
                    'user_id' => auth()->id(),
                    'estado' => EstadoComprobante::Borrador,
                ]);
                $guia->items()->createMany($items);

                return app(GuiaService::class)->emitir($guia->load('empresa'));
            });
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())
                ->mapWithKeys(fn ($mensajes, $campo) => ["data.{$campo}" => $mensajes])
                ->all());
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Guía emitida: se está enviando a SUNAT';
    }

    protected function getRedirectUrl(): string
    {
        return GuiaRemisionResource::getUrl('view', ['record' => $this->record]);
    }

    protected function getFormActions(): array
    {
        return [
            $this->getCreateFormAction()->label('Emitir guía'),
            $this->getCancelFormAction(),
        ];
    }
}
