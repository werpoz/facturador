<?php

namespace App\Filament\Resources\Plataforma;

use App\Enums\AlExceder;
use App\Filament\Concerns\EtiquetasEnEspanol;
use App\Filament\Concerns\SoloPlataforma;
use App\Filament\Resources\Plataforma\Pages\ListClientesPlataforma;
use App\Models\Empresa;
use App\Models\Plan;
use App\Services\Plataforma\ControlPlan;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** The platform owner's view of every company: plan, usage and payments. */
class ClientePlataformaResource extends Resource
{
    use EtiquetasEnEspanol, SoloPlataforma;

    protected static ?string $model = Empresa::class;

    protected static ?string $slug = 'plataforma/empresas';

    protected static bool $isScopedToTenant = false;

    protected static string|UnitEnum|null $navigationGroup = 'Plataforma';

    protected static ?string $navigationLabel = 'Empresas y pagos';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'empresa';

    // Companies are created from the tenant menu, never edited or removed here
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
                TextColumn::make('suscripcion.plan.nombre')->label('Plan')->placeholder('Sin suscripción'),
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
                        $record->suscripcion === null => 'Sin límites',
                        $control()->motivoSoloLectura($record) !== null => 'Solo lectura',
                        default => 'Activa',
                    })
                    ->color(fn (string $state) => ['Solo lectura' => 'danger', 'Activa' => 'success'][$state] ?? 'gray'),
            ])
            ->recordActions([
                self::accionSuscripcion(),
                self::accionPago(),
                self::accionHistorial(),
            ]);
    }

    private static function accionSuscripcion(): Action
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
                Notification::make()->success()->title('Suscripción guardada')->send();
            });
    }

    private static function accionPago(): Action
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

    public static function getPages(): array
    {
        return ['index' => ListClientesPlataforma::route('/')];
    }
}
