<?php

namespace App\Filament\Resources\Comprobantes\Pages;

use App\Enums\EstadoComprobante;
use App\Enums\MotivoNotaCredito;
use App\Enums\TipoComprobante;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\Comprobantes\Pages\Concerns\PreparaDatosComprobante;
use App\Filament\Resources\Comprobantes\Pages\Concerns\PrevisualizaComprobante;
use App\Filament\Resources\Comprobantes\Pages\Concerns\SugiereDetraccion;
use App\Filament\Resources\Comprobantes\Schemas\ComprobanteForm;
use App\Models\Comprobante;
use App\Services\Facturacion\EmisionService;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Icons\Heroicon;

class CreateComprobante extends CreateRecord
{
    use PreparaDatosComprobante;
    use PrevisualizaComprobante;
    use SugiereDetraccion;

    protected static string $resource = ComprobanteResource::class;

    protected static bool $canCreateAnother = false;

    public bool $emitirAlGuardar = false;

    public function getTitle(): string
    {
        return 'Nuevo comprobante';
    }

    /**
     * El formulario se llena UNA sola vez. Llenarlo dos veces (defaults y luego datos)
     * hace que el Repeater mezcle el ítem vacío por defecto con los ítems copiados.
     */
    protected function fillForm(): void
    {
        $this->callHook('beforeFill');

        $empresaId = Filament::getTenant()->id;
        $refId = request()->query('referencia');
        $ref = $refId ? Comprobante::with('items')->where('empresa_id', $empresaId)->find($refId) : null;

        $tipo = TipoComprobante::tryFrom((string) request()->query('tipo'));

        if ($ref) {
            // /comprobantes/create?referencia=ID[&tipo=08] → credit (default) or debit note, preloaded
            $nota = $tipo === TipoComprobante::NotaDebito && ! Permisos::soloNotasDeCredito()
                ? TipoComprobante::NotaDebito : TipoComprobante::NotaCredito;
            $motivo = $nota === TipoComprobante::NotaCredito
                ? MotivoNotaCredito::tryFrom((string) request()->query('motivo')) : null;

            $this->form->fill(ComprobanteForm::datosDesdeReferencia($ref, $nota) + [
                'fecha_emision' => now()->toDateString(),
                'motivo_codigo' => $motivo?->value,
                'motivo_descripcion' => $motivo?->sustentoSugerido(),
            ]);
        } else {
            $this->form->fill();

            // A read-only company can only issue credit notes, and those start from the list
            if (Permisos::soloNotasDeCredito()) {
                $this->redirect(ComprobanteResource::getUrl('index'));
            }

            // /comprobantes/create?tipo=01 → abre con ese tipo (accesos rápidos F, B)
            if ($tipo && ! $tipo->esNota()) {
                $this->data['tipo_comprobante'] = $tipo;
                $this->data['serie_id'] = ComprobanteForm::serieDefecto($tipo);
            }
        }

        $this->callHook('afterFill');
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = $this->prepararDatos($data);
        $data['estado'] = EstadoComprobante::Borrador;
        $data['user_id'] = auth()->id();

        return $data;
    }

    protected function afterCreate(): void
    {
        app(EmisionService::class)->recalcular($this->record);

        if ($this->emitirAlGuardar) {
            $this->emitirRegistro();
        }
    }

    public function guardarYEmitir(): void
    {
        $this->emitirAlGuardar = true;
        $this->create();
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('guardarYEmitir')
                ->label('Guardar y emitir')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('success')
                ->action('guardarYEmitir')
                ->keyBindings(['mod+enter']),
            $this->vistaPreviaAction(),
            $this->getCreateFormAction()->label('Guardar borrador')->color('gray'),
            $this->getCancelFormAction(),
        ];
    }

    protected function getCreatedNotification(): ?Notification
    {
        return $this->emitirAlGuardar ? null : parent::getCreatedNotification();
    }

    protected function getRedirectUrl(): string
    {
        return $this->urlTrasGuardar();
    }
}
