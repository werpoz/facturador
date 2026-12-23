<?php

namespace App\Filament\Resources\Cotizaciones\Pages;

use App\Enums\Moneda;
use App\Filament\Resources\Comprobantes\Schemas\ComprobanteForm;
use App\Filament\Resources\Cotizaciones\CotizacionResource;
use App\Models\Cotizacion;
use App\Services\Cotizaciones\CotizacionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreateCotizacion extends CreateRecord
{
    protected static string $resource = CotizacionResource::class;

    protected static bool $canCreateAnother = false;

    #[Locked]
    public ?int $origenId = null;

    #[Locked]
    public bool $esNuevaVersion = false;

    public function getTitle(): string
    {
        $origen = $this->origen();

        return match (true) {
            $origen === null => 'Nueva cotización',
            $this->esNuevaVersion => "Corregir {$origen->codigo} (nueva versión)",
            default => "Duplicar {$origen->codigo}",
        };
    }

    private function origen(): ?Cotizacion
    {
        return $this->origenId ? Filament::getTenant()->cotizaciones()->with('items')->find($this->origenId) : null;
    }

    /** ?basada=ID copies a quote, keeping its prices; &version=1 replaces it. */
    protected function fillForm(): void
    {
        $this->origenId = request()->integer('basada') ?: null;
        $origen = $this->origen();
        $this->origenId = $origen?->id;
        $this->esNuevaVersion = $origen !== null && request()->boolean('version');

        if (! $origen) {
            $this->form->fill();

            return;
        }

        // Someone who cannot set prices only keeps them while the origin is still valid
        $preciosDeCatalogo = $origen->vencida() && ! ComprobanteForm::precioLibre();

        $this->form->fill([
            'cliente_id' => $origen->cliente_id,
            'sucursal_id' => $origen->sucursal_id,
            'moneda' => $origen->moneda ?? Moneda::Soles,
            'valida_hasta' => today()->addDays(CotizacionService::DIAS_VALIDEZ)->toDateString(),
            'observaciones' => $origen->observaciones,
            'items' => $origen->items->map(function ($i) use ($preciosDeCatalogo) {
                $producto = $preciosDeCatalogo && $i->producto_id ? Filament::getTenant()->productos()->find($i->producto_id) : null;

                return [
                    'producto_id' => $i->producto_id,
                    'codigo' => $i->codigo,
                    'descripcion' => $i->descripcion,
                    'unidad_medida' => $i->unidad_medida->value,
                    'cantidad' => (string) (float) $i->cantidad,
                    'precio_unitario' => $producto ? $producto->precioConIgv() : (string) $i->precio_unitario,
                    'tipo_afectacion_igv' => $i->tipo_afectacion_igv->value,
                ];
            })->all(),
        ]);

        if ($preciosDeCatalogo) {
            Notification::make()->warning()->title("{$origen->codigo} está vencida: se usan los precios actuales del catálogo")->send();
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        $items = $data['items'] ?? [];
        unset($data['items']);

        try {
            return app(CotizacionService::class)->crear(Filament::getTenant(), $data, $items, $this->origen(), $this->esNuevaVersion);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('No se pudo guardar')->body(collect($e->errors())->flatten()->implode(' '))->send();

            throw ValidationException::withMessages(collect($e->errors())
                ->mapWithKeys(fn ($mensajes, $campo) => ["data.{$campo}" => $mensajes])->all());
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Cotización guardada';
    }

    protected function getRedirectUrl(): string
    {
        return CotizacionResource::getUrl('view', ['record' => $this->record]);
    }

    protected function getFormActions(): array
    {
        return [
            // Saving is final, so the button says it
            $this->getCreateFormAction()->label('Guardar cotización (no se podrá editar)'),
            $this->getCancelFormAction(),
        ];
    }
}
