<?php

namespace Tests\Feature;

use App\Enums\AlExceder;
use App\Filament\Backoffice\Resources\Pages\ViewClientePlataforma;
use App\Filament\Backoffice\Widgets\PorAtender;
use App\Models\Empresa;
use App\Models\Suscripcion;
use App\Models\User;
use App\Services\Plataforma\ResumenPlataforma;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ResumenPlataformaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::first();
        $this->actingAs(User::where('email', 'admin@demo.pe')->firstOrFail());
        Filament::setCurrentPanel('backoffice');
        Filament::bootCurrentPanel();
    }

    private function suscribir(array $datos = []): Suscripcion
    {
        return Suscripcion::create($datos + [
            'empresa_id' => $this->empresa->id, 'precio' => 50, 'precio_excedente' => 0.5,
            'al_exceder' => AlExceder::Bloquear, 'inicio' => today()->subDays(10), 'vence' => today()->addDays(20),
        ]);
    }

    private function resumen(): array
    {
        return app(ResumenPlataforma::class)->totales();
    }

    public function test_cuenta_cobros_del_mes_y_el_estado_de_cada_cliente(): void
    {
        $s = $this->suscribir();
        $s->registrarPago(50, 0);
        $s->pagos()->create(['fecha' => today()->startOfMonth()->subDay(), 'monto' => 99, 'meses' => 0]);

        $this->assertSame(
            ['cobrado_mes' => 50.0, 'excedente' => 0.0, 'activas' => 1, 'por_vencer' => 0, 'solo_lectura' => 0],
            $this->resumen(),
        );

        $s->update(['vence' => today()->addDays(3)]);
        $this->assertSame([1, 0], [$this->resumen()['por_vencer'], $this->resumen()['solo_lectura']]);

        $s->update(['vence' => today()->subDay()]);
        $this->assertSame([0, 0, 1], array_values(array_slice($this->resumen(), 2)));
    }

    public function test_para_atender_lista_solo_a_quien_necesita_algo(): void
    {
        Livewire::test(PorAtender::class)->assertDontSee($this->empresa->razon_social);

        $s = $this->suscribir();
        $this->assertSame([], app(ResumenPlataforma::class)->porAtender()->all());

        $s->update(['vence' => today()->subDay()]);
        Livewire::test(PorAtender::class)->assertSee($this->empresa->razon_social)->assertSee('Solo lectura');

        $s->update(['vence' => today()->addDays(2)]);
        $this->assertSame('Por vencer', app(ResumenPlataforma::class)->porAtender()->sole()['motivo']);

        $s->update(['vence' => today()->addDays(20), 'limite_documentos' => 0, 'al_exceder' => AlExceder::Cobrar]);
        $this->assertSame('Cerca del tope', app(ResumenPlataforma::class)->porAtender()->sole()['motivo']);
    }

    public function test_el_inicio_y_la_ficha_son_solo_del_superadmin(): void
    {
        $this->suscribir()->registrarPago(50, 0, 'yape de diciembre');
        $ficha = "/backoffice/empresas/{$this->empresa->id}";

        $this->get('/backoffice')->assertOk()->assertSee('Escritorio');
        $this->get($ficha)->assertOk()->assertSee($this->empresa->ruc)->assertSee('vendedor@demo.pe')
            ->assertSee('yape de diciembre')->assertSee('Simulado');

        Livewire::test(ViewClientePlataforma::class, ['record' => $this->empresa->id])
            ->callAction('pago', ['monto' => 30, 'meses' => 1])
            ->assertHasNoFormErrors()
            ->assertSee('30.00');

        $this->actingAs(User::where('email', 'vendedor@demo.pe')->firstOrFail());
        $this->get('/backoffice')->assertForbidden();
        $this->get($ficha)->assertForbidden();
    }
}
