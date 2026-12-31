<?php

namespace Tests\Feature;

use App\Enums\EstadoCompra;
use App\Filament\Resources\Compras\CompraResource;
use App\Filament\Resources\Compras\Pages\ListCompras;
use App\Filament\Resources\Compras\Pages\ViewCompra;
use App\Models\Compra;
use App\Models\Empresa;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\Compras\CompraService;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Cuentas por pagar: lo que se le debe a cada proveedor, cuándo vence y cómo se va pagando. */
class CuentasPorPagarTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Proveedor $proveedor;

    private CompraService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::oldest('id')->first();
        $this->entrarComo('admin@demo.pe');
        $this->svc = app(CompraService::class);
        $this->proveedor = $this->empresa->proveedores()->firstOrCreate(
            ['tipo_documento' => '6', 'numero_documento' => '20111222333'],
            ['razon_social' => 'MAYORISTA TEST SAC'],
        );
    }

    private function entrarComo(string $email): void
    {
        $this->actingAs(User::where('email', $email)->firstOrFail());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->empresa);
        Filament::bootCurrentPanel();
    }

    /** Compra de S/ 118.00 (1 × 118 gravado) */
    private function compra(string $numero = '1', string $forma = 'credito', string $vence = '2026-12-31'): Compra
    {
        return $this->svc->registrar($this->empresa, [
            'proveedor_id' => $this->proveedor->id,
            'tipo_documento' => '01',
            'serie' => 'F001',
            'numero' => $numero,
            'fecha_emision' => '2026-12-01',
            'forma_pago' => $forma,
            'fecha_vencimiento' => $forma === 'credito' ? $vence : null,
            'medio_pago' => $forma === 'contado' ? 'efectivo' : null,
            'items' => [[
                'producto_id' => $this->empresa->productos()->where('codigo', 'P002')->value('id'),
                'cantidad' => '1', 'costo_unitario' => '118', 'tipo_afectacion_igv' => '10',
            ]],
        ]);
    }

    private function pago(string $monto, string $fecha = '2026-12-02'): array
    {
        return ['fecha' => $fecha, 'medio' => 'transferencia', 'monto' => $monto, 'referencia' => 'OP-1'];
    }

    public function test_pagos_parciales_hasta_cancelar_la_deuda(): void
    {
        $compra = $this->compra();

        $this->svc->registrarPago($compra, $this->pago('18'));
        $compra->refresh();
        $this->assertSame(EstadoCompra::Parcial, $compra->estado);
        $this->assertSame('18.00', (string) $compra->pagado);
        $this->assertSame('100.00', (string) $compra->saldo);

        $this->svc->registrarPago($compra, $this->pago('100'));
        $compra->refresh();
        $this->assertSame(EstadoCompra::Pagada, $compra->estado);
        $this->assertSame('0.00', (string) $compra->saldo);
        $this->assertSame(2, $compra->pagos()->count());
        $this->assertDatabaseHas('pagos_compra', ['compra_id' => $compra->id, 'monto' => '18.00', 'referencia' => 'OP-1']);
    }

    public function test_no_se_paga_mas_de_lo_que_se_debe_ni_montos_en_cero(): void
    {
        $compra = $this->compra();

        $this->assertRechaza('monto', fn () => $this->svc->registrarPago($compra, $this->pago('118.01')));
        $this->assertRechaza('monto', fn () => $this->svc->registrarPago($compra, $this->pago('0')));
        $this->assertRechaza('monto', fn () => $this->svc->registrarPago($compra, $this->pago('0.001'))); // redondea a 0.00
        $this->assertSame('118.00', (string) $compra->fresh()->saldo);
        $this->assertSame(0, $compra->pagos()->count());
    }

    public function test_el_pago_no_puede_ser_anterior_a_la_compra(): void
    {
        $this->assertRechaza('fecha', fn () => $this->svc->registrarPago($this->compra(), $this->pago('10', '2026-11-30')));
    }

    public function test_no_se_paga_una_compra_pagada_ni_una_anulada(): void
    {
        $contado = $this->compra('1', 'contado');
        $anulada = $this->svc->anular($this->compra('2'), 'Error');

        $this->assertRechaza('compra', fn () => $this->svc->registrarPago($contado, $this->pago('1')));
        $this->assertRechaza('compra', fn () => $this->svc->registrarPago($anulada, $this->pago('1')));
    }

    public function test_una_compra_con_pagos_no_se_anula(): void
    {
        $compra = $this->compra();
        $this->svc->registrarPago($compra, $this->pago('10'));

        $this->assertRechaza('compra', fn () => $this->svc->anular($compra->fresh(), 'Error'));
        $this->assertSame(EstadoCompra::Parcial, $compra->fresh()->estado);
    }

    public function test_el_contador_no_registra_pagos(): void
    {
        $compra = $this->compra();
        $this->entrarComo('contador@demo.pe');

        $this->assertRechaza('permiso', fn () => $this->svc->registrarPago($compra, $this->pago('10')));
        Livewire::test(ViewCompra::class, ['record' => $compra->getRouteKey()])
            ->assertActionHidden('pagar')
            ->assertActionHidden('anular');
    }

    public function test_registrar_pago_desde_el_detalle(): void
    {
        $compra = $this->compra();

        Livewire::test(ViewCompra::class, ['record' => $compra->getRouteKey()])
            ->assertActionVisible('pagar')
            ->callAction('pagar', ['fecha' => '2026-12-02', 'medio' => 'yape', 'monto' => '50'])
            ->assertHasNoActionErrors();

        $this->assertSame('68.00', (string) $compra->fresh()->saldo);
        $this->get(CompraResource::getUrl('view', ['record' => $compra]))
            ->assertOk()->assertSee('Yape');
    }

    public function test_por_pagar_y_vencidas_con_el_total_adeudado(): void
    {
        $alDia = $this->compra('1', 'credito', '2099-12-31');
        $vencida = $this->compra('2', 'credito', '2026-12-01');
        $pagada = $this->compra('3', 'contado');

        Livewire::test(ListCompras::class)
            ->assertSee('S/ 236.00')                        // total por pagar
            ->set('activeTab', 'por_pagar')
            ->assertCanSeeTableRecords([$alDia, $vencida])
            ->assertCanNotSeeTableRecords([$pagada])
            ->set('activeTab', 'vencidas')
            ->assertCanSeeTableRecords([$vencida])
            ->assertCanNotSeeTableRecords([$alDia, $pagada]);
    }

    private function assertRechaza(string $campo, callable $accion): void
    {
        try {
            $accion();
            $this->fail("Se esperaba un error en \"{$campo}\".");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($campo, $e->errors(), 'Errores: '.json_encode($e->errors()));
        }
    }

    public function test_a_mistyped_supplier_payment_can_be_voided(): void
    {
        $compra = $this->compra();
        $this->svc->registrarPago($compra, $this->pago('18'));
        $this->svc->registrarPago($compra, $this->pago('100'));
        $wrong = $compra->pagos()->where('monto', '100')->firstOrFail();

        Livewire::test(ViewCompra::class, ['record' => $compra->id])
            ->callAction('anularPago', ['pago_id' => $wrong->id])
            ->assertHasNoActionErrors();

        $compra->refresh();
        $this->assertSame(EstadoCompra::Parcial, $compra->estado);
        $this->assertSame(['18.00', '100.00'], [(string) $compra->pagado, (string) $compra->saldo]);
        $this->assertNotNull($wrong->fresh()->anulado_at);
        $this->assertRechaza('pago', fn () => $this->svc->anularPago($wrong));

        $this->svc->anularPago($compra->pagos()->whereNull('anulado_at')->firstOrFail());
        $this->assertSame(EstadoCompra::Pendiente, $compra->fresh()->estado);
    }

    public function test_the_payment_of_a_cash_purchase_is_only_voided_with_the_purchase(): void
    {
        $compra = $this->compra(forma: 'contado');

        $this->assertRechaza('pago', fn () => $this->svc->anularPago($compra->pagos()->firstOrFail()));
        Livewire::test(ViewCompra::class, ['record' => $compra->id])->assertActionHidden('anularPago');
    }
}
