<?php

namespace App\Filament\Backoffice\Resources;

use App\Enums\AlExceder;
use App\Enums\EstadoComprobante;
use App\Models\Comprobante;
use App\Models\GuiaRemision;
use Illuminate\Support\Collection;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Concerns\SoloPlataforma;
use App\Filament\Backoffice\Resources\Pages\ListClientesPlataforma;
use App\Filament\Backoffice\Resources\Pages\ViewClientePlataforma;
use App\Models\Empresa;
use App\Models\Plan;
use App\Services\Plataforma\ControlPlan;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** The platform owner's view of every company: plan, usage and payments. */
class ClientePlataformaResource extends Resource
{
    use EtiquetasEnEspanol, SoloPlataforma;

    protected static ?string $model = Empresa::class;

    protected static ?string $slug = 'empresas';

    protected static ?string $navigationLabel = 'Empresas y pagos';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'empresa';

    // Companies are created by the "Nueva empresa" action, never edited or removed here
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        $control = fn () => app(ControlPlan::class);

        return $table
            ->columns([
                TextColumn::make('razon_social')->label('Empresa')->searchable()->wrap()
                    ->description(fn (Empresa $record) => $record->ruc),
                TextColumn::make('plan')->label('Plan')
                    ->state(fn (Empresa $record) => self::nombrePlan($record))
                    ->placeholder('Sin suscripción'),
                TextColumn::make('consumo')->label('Documentos del periodo')
                    ->state(fn (Empresa $record) => ($s = $record->suscripcion)
                        ? $control()->usados($s).' / '.($s->limite_documentos ?? 'sin tope')
                        : null)
                    ->placeholder('—'),
                TextColumn::make('excedente')->label('Excedente a cobrar')
                    ->state(function (Empresa $record) use ($control) {
                        $s = $record->suscripcion;
                        $n = $s ? $control()->excedentesDelPeriodoAnterior($s) : 0;

                        return $n ? "{$n} docs · S/ ".number_format($n * (float) $s->precio_excedente, 2) : null;
                    })
                    ->description('Periodo anterior')
                    ->placeholder('—'),
                TextColumn::make('suscripcion.vence')->label('Vence')->date('d/m/Y')->placeholder('—'),
                TextColumn::make('situacion')->label('Estado')->badge()
                    ->state(fn (Empresa $record) => match (true) {
                        $record->suspendida_motivo !== null => 'Suspendida',
                        $record->suscripcion === null => 'Sin límites',
                        $control()->motivoSoloLectura($record) !== null => 'Solo lectura',
                        default => 'Activa',
                    })
                    ->color(fn (string $state) => ['Suspendida' => 'danger', 'Solo lectura' => 'danger', 'Activa' => 'success'][$state] ?? 'gray'),
            ])
            ->recordUrl(fn (Empresa $record) => self::getUrl('view', ['record' => $record]))
            ->recordActions([
                self::accionSuscripcion(),
                self::accionPago(),
                self::accionHistorial(),
            ]);
    }

    /** The latest 50 invoices, notes and guides of the company that did not reach SUNAT. */
    private static function documentosConProblemas(Empresa $empresa): Collection
    {
        return collect([Comprobante::class, GuiaRemision::class])
            ->flatMap(fn (string $modelo) => $modelo::query()
                ->withoutGlobalScopes()
                ->where('empresa_id', $empresa->id)
                ->whereNotNull('correlativo')
                ->where(fn ($q) => $q->whereIn('estado', [EstadoComprobante::Rechazado, EstadoComprobante::Error])
                    ->orWhereNotNull('revision_at'))
                ->latest('emitido_at')->limit(50)->get())
            ->sortByDesc('emitido_at')->take(50)->values();
    }

    /** A subscription without a plan was agreed with that client. */
    private static function nombrePlan(Empresa $empresa): ?string
    {
        $s = $empresa->suscripcion;

        return $s ? ($s->plan?->nombre ?? 'A medida') : null;
    }

    public static function accionSuscripcion(): Action
    {
        return Action::make('suscripcion')
            ->label('Suscripción')
            ->icon('heroicon-o-adjustments-horizontal')
            ->visible(fn () => self::esSuperadmin())
            ->fillForm(fn (Empresa $record) => $record->suscripcion
                ? [
                    ...$record->suscripcion->only(['plan_id', 'limite_documentos', 'limite_usuarios', 'precio', 'precio_excedente']),
                    'al_exceder' => $record->suscripcion->al_exceder->value,
                    'inicio' => $record->suscripcion->inicio->toDateString(),
                    'vence' => $record->suscripcion->vence->toDateString(),
                ]
                : [
                    'al_exceder' => AlExceder::Bloquear->value,
                    'precio' => 0, 'precio_excedente' => 0,
                    'inicio' => today()->toDateString(),
                    'vence' => today()->addMonthNoOverflow()->toDateString(),
                ])
            ->schema([
                Select::make('plan_id')
                    ->label('Plan')
                    ->options(fn (Empresa $record) => Plan::query()->where('activo', true)
                        ->orWhere('id', $record->suscripcion?->plan_id)->pluck('nombre', 'id'))
                    ->helperText('Copia sus valores; puedes ajustarlos para este cliente.')
                    ->live()
                    ->afterStateUpdated(function (Set $set, $state) {
                        if ($plan = Plan::find($state)) {
                            foreach (['limite_documentos', 'limite_usuarios', 'precio', 'precio_excedente'] as $campo) {
                                $set($campo, $plan->{$campo});
                            }
                        }
                    }),
                TextInput::make('limite_documentos')->label('Documentos por mes')->integer()->minValue(0)->placeholder('Sin tope'),
                TextInput::make('limite_usuarios')->label('Usuarios')->integer()->minValue(1)->placeholder('Sin tope'),
                TextInput::make('precio')->label('Precio mensual (S/)')->numeric()->minValue(0)->required(),
                TextInput::make('precio_excedente')->label('Precio por documento extra (S/)')->numeric()->minValue(0)->required(),
                Select::make('al_exceder')->label('Al pasar el tope')->options(AlExceder::class)->required(),
                DatePicker::make('inicio')->label('Inicio')->required()->native(false)->displayFormat('d/m/Y'),
                DatePicker::make('vence')->label('Vence')->required()->native(false)->displayFormat('d/m/Y')->afterOrEqual('inicio'),
            ])
            ->action(function (Empresa $record, array $data) {
                $record->suscripcion()->updateOrCreate([], $data);
                $record->unsetRelation('suscripcion');
                ControlPlan::olvidar();
                Notification::make()->success()->title('Suscripción guardada')->send();
            });
    }

    public static function accionPago(): Action
    {
        return Action::make('pago')
            ->label('Registrar pago')
            ->icon('heroicon-o-banknotes')
            ->color('success')
            ->visible(fn (Empresa $record) => self::esSuperadmin() && $record->suscripcion !== null)
            ->fillForm(fn (Empresa $record) => ['monto' => $record->suscripcion->precio, 'meses' => 1])
            ->schema([
                TextInput::make('monto')->label('Monto (S/)')->numeric()->minValue(0)->required(),
                TextInput::make('meses')->label('Meses que cubre')->integer()->minValue(0)->maxValue(36)->required()
                    ->helperText('Pon 0 si solo cobras excedente: no extiende el vencimiento.'),
                TextInput::make('nota')->maxLength(255),
            ])
            ->action(function (Empresa $record, array $data) {
                $record->suscripcion->registrarPago($data['monto'], (int) $data['meses'], $data['nota'] ?? null);
                Notification::make()->success()->title('Pago registrado')->send();
            });
    }

    private static function accionHistorial(): Action
    {
        return Action::make('historial')
            ->label('Pagos')
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->visible(fn (Empresa $record) => self::esSuperadmin() && $record->suscripcion !== null)
            ->modalHeading(fn (Empresa $record) => "Pagos de {$record->razon_social}")
            ->modalContent(fn (Empresa $record) => view('filament.plataforma.pagos', [
                'pagos' => $record->suscripcion->pagos()->latest('id')->get(),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar');
    }

    public static function infolist(Schema $schema): Schema
    {
        $control = fn () => app(ControlPlan::class);

        return $schema->components([
            Section::make('Suscripción')->columns(4)->columnSpanFull()->schema([
                TextEntry::make('plan')->label('Plan')
                    ->state(fn (Empresa $record) => self::nombrePlan($record))
                    ->placeholder('Sin suscripción'),
                TextEntry::make('suscripcion.precio')->label('Precio mensual')->money('PEN')->placeholder('—'),
                TextEntry::make('suscripcion.vence')->label('Vence')->date('d/m/Y')->placeholder('—'),
                TextEntry::make('suscripcion.al_exceder')->label('Al pasar el tope')->placeholder('—'),
                TextEntry::make('consumo')->label('Documentos del periodo')
                    ->state(fn (Empresa $record) => ($s = $record->suscripcion)
                        ? $control()->usados($s).' / '.($s->limite_documentos ?? 'sin tope')
                        : null)
                    ->placeholder('—'),
                TextEntry::make('limite_usuarios')->label('Usuarios permitidos')
                    ->state(fn (Empresa $record) => $record->suscripcion?->limite_usuarios)->placeholder('Sin tope'),
                TextEntry::make('lectura')->label('Solo lectura')->columnSpan(2)
                    ->state(fn (Empresa $record) => $control()->motivoSoloLectura($record))
                    ->color('danger')->placeholder('No'),
            ]),
            Section::make('Empresa')->columns(4)->columnSpanFull()->schema([
                TextEntry::make('ruc')->label('RUC'),
                TextEntry::make('regimen_tributario')->label('Régimen'),
                TextEntry::make('telefono')->label('Teléfono')->placeholder('—'),
                TextEntry::make('email')->label('Correo')->placeholder('—'),
                TextEntry::make('conexion')->label('Conexión con SUNAT')->badge()
                    ->state(fn (Empresa $record) => match (true) {
                        $record->usaSimulador() => 'Simulado (no envía nada)',
                        $record->pse_entorno !== 'produccion' => 'En pruebas',
                        default => 'Producción',
                    })
                    ->color(fn (string $state) => $state === 'Producción' ? 'success' : 'warning'),
                TextEntry::make('created_at')->label('Cliente desde')->date('d/m/Y'),
            ]),
            Section::make('Usuarios')->columnSpanFull()->schema([
                RepeatableEntry::make('membresias')->hiddenLabel()->columns(3)->schema([
                    TextEntry::make('user.name')->label('Nombre'),
                    TextEntry::make('user.email')->label('Correo'),
                    TextEntry::make('rol')->label('Rol'),
                ]),
            ]),
            Section::make('Documentos con problemas')
                ->description('Rechazados por SUNAT, con error de envío o esperando revisión.')
                ->columnSpanFull()->schema([
                    View::make('filament.plataforma.problemas')
                        ->viewData(fn (Empresa $record) => ['documentos' => self::documentosConProblemas($record)]),
                ]),
            Section::make('Pagos')->columnSpanFull()->schema([
                View::make('filament.plataforma.pagos')
                    ->viewData(fn (Empresa $record) => [
                        'pagos' => $record->suscripcion?->pagos()->latest('id')->get() ?? collect(),
                    ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClientesPlataforma::route('/'),
            'view' => ViewClientePlataforma::route('/{record}'),
        ];
    }
}
