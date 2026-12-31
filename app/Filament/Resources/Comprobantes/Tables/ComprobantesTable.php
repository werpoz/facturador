<?php

namespace App\Filament\Resources\Comprobantes\Tables;

use App\Enums\EstadoComprobante;
use App\Enums\Permiso;
use App\Enums\TipoComprobante;
use App\Filament\Resources\Comprobantes\AccionesEnvio;
use App\Filament\Resources\Comprobantes\ComprobanteResource;
use App\Filament\Resources\GuiasRemision\GuiaRemisionResource;
use App\Models\Comprobante;
use App\Services\Facturacion\BajaService;
use App\Services\Facturacion\EmisionService;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class ComprobantesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('cliente'))
            ->columns([
                TextColumn::make('fecha_emision')->label('Fecha')->date('d/m/Y')->sortable()->visibleFrom('md'),
                // En celular: una sola columna con número, cliente y fecha (sin desplazarse de lado)
                TextColumn::make('resumen')
                    ->label('Comprobante')
                    ->hiddenFrom('md')
                    ->getStateUsing(fn (Comprobante $r) => $r->numero)
                    ->weight('bold')
                    ->description(fn (Comprobante $r) => str($r->cliente->razon_social)->limit(18).' · '.$r->fecha_emision->format('d/m')),
                TextColumn::make('tipo_comprobante')->label('Tipo')->badge()->color('gray')->visibleFrom('lg'),
                TextColumn::make('numero')
                    ->label('Número')
                    ->weight('bold')
                    ->visibleFrom('md')
                    ->searchable(query: fn (Builder $query, string $search) => self::buscarNumero($query, $search)),
                TextColumn::make('cliente.razon_social')
                    ->label('Cliente')
                    ->description(fn (Comprobante $r) => $r->cliente->numero_documento)
                    ->searchable(['razon_social', 'numero_documento'])
                    ->wrap()
                    ->visibleFrom('md'),
                TextColumn::make('total')
                    ->money(fn (Comprobante $r) => $r->moneda->value, locale: 'es_PE')
                    ->sortable()
                    ->alignEnd(),
                TextColumn::make('estado')->badge()->tooltip(fn (Comprobante $r) => $r->sunat_mensaje),
                TextColumn::make('plazo')
                    ->label('Plazo SUNAT')
                    ->badge()
                    ->getStateUsing(fn (Comprobante $r) => ! $r->estaPorAtender() ? null : match (true) {
                        $r->diasParaVencer() < 0 => 'Vencido',
                        $r->diasParaVencer() === 0 => 'Vence hoy',
                        default => 'Quedan '.$r->diasParaVencer().' día'.($r->diasParaVencer() === 1 ? '' : 's'),
                    })
                    ->color(fn (Comprobante $r) => $r->diasParaVencer() <= 0 ? 'danger' : ($r->diasParaVencer() === 1 ? 'warning' : 'gray'))
                    ->placeholder('')
                    // Solo ocupa espacio donde importa: en la pestaña de pendientes
                    ->visible(fn ($livewire) => ($livewire->activeTab ?? null) === 'por-atender'),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('estado')->options(EstadoComprobante::class)->multiple(),
                SelectFilter::make('tipo_comprobante')->label('Tipo')->options(collect(TipoComprobante::cases())->filter->esDeVenta()->mapWithKeys(fn (TipoComprobante $t) => [$t->value => $t->getLabel()])),
                Filter::make('fecha')
                    ->schema([
                        DatePicker::make('desde'),
                        DatePicker::make('hasta'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $d) => $q->whereDate('fecha_emision', '>=', $d))
                        ->when($data['hasta'] ?? null, fn ($q, $d) => $q->whereDate('fecha_emision', '<=', $d))),
            ])
            ->recordActions([
                self::accionEmitir(),
                self::accionVistaPrevia(),
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    self::accionDuplicar(),
                    Action::make('imprimir')
                        ->label('Imprimir')
                        ->icon(Heroicon::OutlinedPrinter)
                        ->url(fn (Comprobante $r) => route('comprobantes.imprimir', $r))
                        ->openUrlInNewTab()
                        ->visible(fn (Comprobante $r) => $r->correlativo !== null),
                    ...AccionesEnvio::todas(),
                    ...self::accionesArchivos(),
                    self::accionGuia(),
                    self::accionBaja(),
                    self::accionNota(TipoComprobante::NotaCredito),
                    self::accionNota(TipoComprobante::NotaDebito),
                ]),
            ]);
    }

    /** Credit or debit note over an accepted invoice or receipt; used in the list and the detail page. */
    public static function accionNota(TipoComprobante $tipo): Action
    {
        $credito = $tipo === TipoComprobante::NotaCredito;

        return Action::make($credito ? 'nota_credito' : 'nota_debito')
            ->label($credito ? 'Nota de crédito' : 'Nota de débito')
            ->icon($credito ? Heroicon::OutlinedReceiptRefund : Heroicon::OutlinedReceiptPercent)
            ->color('gray')
            ->url(fn (Comprobante $r) => ComprobanteResource::getUrl('create', ['tipo' => $tipo->value, 'referencia' => $r->id]))
            ->visible(fn (Comprobante $r) => Permisos::puede(Permiso::EmitirNotas)
                && ($credito || ! Permisos::soloNotasDeCredito())
                && ! $r->tipo_comprobante->esNota()
                && in_array($r->estado, [EstadoComprobante::Aceptado, EstadoComprobante::Observado], true));
    }

    /** Archivos que devuelve el PSE; solo aparecen los que existen. Se usan en el listado y en el detalle. */
    public static function accionesArchivos(): array
    {
        return [
            Action::make('pdf')->label('PDF (PSE)')->icon(Heroicon::OutlinedDocumentArrowDown)
                ->url(fn (Comprobante $r) => $r->enlace_pdf)->openUrlInNewTab()
                ->visible(fn (Comprobante $r) => filled($r->enlace_pdf)),
            Action::make('xml')->label('XML')->icon(Heroicon::OutlinedCodeBracket)
                ->url(fn (Comprobante $r) => $r->enlace_xml)->openUrlInNewTab()
                ->visible(fn (Comprobante $r) => filled($r->enlace_xml)),
            Action::make('cdr')->label('CDR')->icon(Heroicon::OutlinedShieldCheck)
                ->url(fn (Comprobante $r) => $r->enlace_cdr)->openUrlInNewTab()
                ->visible(fn (Comprobante $r) => filled($r->enlace_cdr)),
        ];
    }

    /**
     * "F001-123" o "F001-00000123" → esa serie y ese número exactos;
     * "F001" → toda la serie; "123" → ese número en cualquier serie.
     */
    public static function buscarNumero(Builder $query, string $search): Builder
    {
        $search = strtoupper(trim($search));

        if (preg_match('/^([A-Z][A-Z0-9]{3})\s*-\s*0*(\d+)$/', $search, $m)) {
            return $query->where('serie', $m[1])->where('correlativo', (int) $m[2]);
        }
        if (preg_match('/^0*(\d+)$/', $search, $m)) {
            // Longer numbers are a RUC or DNI: they do not fit the column and PostgreSQL rejects the query
            return $query->whereIn('correlativo', strlen($m[1]) > 8 ? [] : [(int) $m[1]]);
        }

        return $query->where('serie', 'like', $search.'%');
    }

    /** Muestra el comprobante tal como se imprime, sin salir del listado; si no tiene valor tributario, la vista lo dice con una marca. */
    public static function accionVistaPrevia(): Action
    {
        return Action::make('vistaPrevia')
            ->label('Vista previa')
            ->icon(Heroicon::OutlinedEye)
            ->iconButton()
            ->tooltip('Vista previa')
            ->slideOver()
            ->modalWidth(Width::FiveExtraLarge)
            ->modalHeading(fn (Comprobante $r) => $r->numero)
            ->modalContent(fn (Comprobante $r) => view('filament.comprobantes.vista-previa', ['url' => route('comprobantes.imprimir', $r)]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar');
    }

    /** Abre la guía de remisión con los datos del comprobante ya cargados (cliente e ítems). */
    public static function accionGuia(): Action
    {
        return Action::make('guia')
            ->label('Guía de remisión')
            ->icon(Heroicon::OutlinedTruck)
            ->url(fn (Comprobante $r) => GuiaRemisionResource::getUrl('create', ['comprobante' => $r->id]))
            ->visible(fn (Comprobante $r) => Permisos::puede(Permiso::EmitirVentas)
                && ! $r->tipo_comprobante->esNota()
                && in_array($r->estado, [EstadoComprobante::Aceptado, EstadoComprobante::Observado], true));
    }

    /** Comunicación de baja ante SUNAT: anula una factura (o nota de factura) sin emitir una nota de crédito. */
    public static function accionBaja(): Action
    {
        return Action::make('baja')
            ->label(fn (Comprobante $r) => $r->tipo_comprobante === TipoComprobante::Boleta ? 'Anular boleta' : 'Dar de baja')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible(fn (Comprobante $r) => Permisos::puede(Permiso::EmitirNotas)
                && in_array($r->estado, [EstadoComprobante::Aceptado, EstadoComprobante::Observado], true)
                && app(BajaService::class)->motivoNoPuede($r) === null)
            ->modalHeading(fn (Comprobante $r) => ($r->tipo_comprobante === TipoComprobante::Boleta ? '¿Anular ' : '¿Dar de baja ').$r->numero.'?')
            ->modalDescription('Úsalo solo si el comprobante NO se entregó al cliente; si ya lo recibió, emite una nota de crédito. Se comunicará a SUNAT que queda anulado. La respuesta puede tardar unos minutos y, una vez aceptada, no se puede deshacer: la mercadería vuelve al inventario y la nota de venta se ajusta.')
            ->modalSubmitActionLabel('Confirmar')
            ->schema([
                Textarea::make('motivo')->label('Motivo de la baja')->required()->minLength(4)->maxLength(250)->rows(2)
                    ->placeholder('Ej.: Error en el RUC del cliente'),
            ])
            ->action(function (Comprobante $record, array $data) {
                try {
                    $baja = app(BajaService::class)->solicitar($record, $data['motivo'], auth()->id());
                    Notification::make()->success()->title("Baja {$baja->identificador} enviada")->body('SUNAT responde en unos minutos; te avisaremos.')->send();
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title('No se pudo dar de baja')
                        ->body(implode("\n", collect($e->errors())->flatten()->all()))->persistent()->send();
                }
            });
    }

    public static function accionDuplicar(): Action
    {
        return Action::make('duplicar')
            ->label('Corregir y volver a emitir')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription('Se creará un borrador nuevo con los mismos datos para que lo corrijas y lo emitas con otro número. El comprobante rechazado se conserva como historial.')
            ->visible(fn (Comprobante $r) => $r->estado === EstadoComprobante::Rechazado && ! $r->reemplazo()->exists()
                && Permisos::puede($r->tipo_comprobante->esNota() ? Permiso::EmitirNotas : Permiso::EmitirVentas))
            ->action(function (Comprobante $record) {
                try {
                    $copia = app(EmisionService::class)->duplicar($record, auth()->id());
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

                    return null;
                }
                Notification::make()->success()->title('Borrador creado')->send();

                return redirect(ComprobanteResource::getUrl('edit', ['record' => $copia]));
            });
    }

    public static function accionEmitir(): Action
    {
        return Action::make('emitir')
            ->label(fn (Comprobante $r) => $r->estado === EstadoComprobante::Error ? 'Reintentar' : 'Emitir')
            ->icon(fn (Comprobante $r) => $r->estado === EstadoComprobante::Error ? Heroicon::OutlinedArrowPath : Heroicon::OutlinedPaperAirplane)
            ->color(fn (Comprobante $r) => $r->estado === EstadoComprobante::Error ? 'warning' : 'success')
            ->button()
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading(fn (Comprobante $r) => $r->estado === EstadoComprobante::Error
                ? "¿Reintentar el envío de {$r->numero}?"
                : "¿Emitir {$r->tipo_comprobante->getLabel()}?")
            ->modalDescription(fn (Comprobante $r) => $r->estado === EstadoComprobante::Error
                ? 'Conserva su número y vuelve a enviarlo a SUNAT; los intentos automáticos empiezan de nuevo.'
                : 'Se asignará el número correlativo y se enviará a SUNAT a través del PSE. Esta acción no se puede deshacer.')
            ->visible(fn (Comprobante $r) => $r->estado->puedeEnviarse() && ComprobanteResource::puedeTrabajar($r))
            ->action(function (Comprobante $record) {
                try {
                    $c = app(EmisionService::class)->emitir($record);
                    Notification::make()->success()
                        ->title("{$c->numero} enviado a la cola de SUNAT")
                        ->send();
                } catch (ValidationException $e) {
                    Notification::make()->danger()
                        ->title('No se pudo emitir')
                        ->body(implode("\n", collect($e->errors())->flatten()->all()))
                        ->persistent()
                        ->send();
                }
            });
    }
}
