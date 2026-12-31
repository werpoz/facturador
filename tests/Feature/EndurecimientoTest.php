<?php

namespace Tests\Feature;

use App\Enums\EstadoComprobante;
use App\Enums\TipoComprobante;
use App\Jobs\EnviarBajaJob;
use App\Jobs\EnviarComprobanteJob;
use App\Jobs\EnviarGuiaJob;
use App\Models\Bitacora;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Facturacion\EmisionService;
use App\Services\Facturacion\Providers\GiorProvider;
use Database\Seeders\DatabaseSeeder;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class EndurecimientoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->company = Empresa::oldest('id')->first();
        $this->user = User::oldest('id')->first();
    }

    private function document(): Comprobante
    {
        $series = $this->company->series()->where('serie', 'B001')->first();
        $document = $this->company->comprobantes()->create(['cliente_id' => $this->company->clientes()->where('tipo_documento', '1')->value('id'),
            'serie_id' => $series->id, 'tipo_comprobante' => TipoComprobante::Boleta, 'serie' => $series->serie,
            'fecha_emision' => today(), 'estado' => EstadoComprobante::Borrador]);
        $document->items()->create(['descripcion' => 'P', 'cantidad' => 1, 'precio_unitario' => 10,
            'tipo_afectacion_igv' => '10', 'valor_unitario' => 0, 'valor_venta' => 0, 'igv' => 0, 'total' => 0]);

        return $document;
    }

    public function test_a_rejected_document_can_only_be_copied_once(): void
    {
        $this->actingAs($this->user);
        $document = $this->document();
        Comprobante::sinProteccion(fn () => $document->update(['estado' => EstadoComprobante::Rechazado]));
        app(EmisionService::class)->duplicar($document);

        try {
            app(EmisionService::class)->duplicar($document);
            $this->fail('A second copy was created');
        } catch (ValidationException) {
        }

        $this->assertSame(1, Comprobante::query()->where('reemplaza_a_id', $document->id)->count());
    }

    public function test_queue_timeouts_leave_room_for_every_call_to_the_provider(): void
    {
        // token, sign, send and status query
        $worstCase = 4 * (int) config('facturacion.gior.timeout');

        foreach ([new EnviarComprobanteJob(1), new EnviarGuiaJob(1), new EnviarBajaJob(1)] as $job) {
            $this->assertGreaterThan($worstCase, $job->timeout, $job::class);
            $this->assertGreaterThan($job->timeout, config('queue.connections.database.retry_after'), $job::class);
        }
    }

    public function test_pages_send_security_headers(): void
    {
        $this->get('/admin/login')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->get('https://localhost/admin/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    private function signIn(string $email, string $password): void
    {
        Filament::setCurrentPanel('admin');
        Livewire::test(Login::class)->fillForm(['email' => $email, 'password' => $password])->call('authenticate');
    }

    private function accessEntries(): array
    {
        return Bitacora::query()->withoutGlobalScopes()->where('accion', 'like', '%ingres%')->orderBy('id')
            ->get(['empresa_id', 'user_id', 'accion', 'descripcion'])->toArray();
    }

    public function test_sign_ins_and_failed_attempts_are_logged_without_secrets(): void
    {
        $this->signIn($this->user->email, 'wrong-password-123');
        $this->signIn('nobody@example.com', 'wrong-password-123');
        $this->signIn($this->user->email, 'password');

        $entries = $this->accessEntries();

        $this->assertSame([
            [$this->company->id, $this->user->id, 'ingreso fallido'],
            [null, null, 'ingreso fallido'],
            [$this->company->id, $this->user->id, 'ingresó'],
        ], array_map(fn (array $e) => [$e['empresa_id'], $e['user_id'], $e['accion']], $entries));
        $this->assertStringNotContainsString('wrong-password-123', json_encode($entries));
        $this->assertStringNotContainsString('nobody@example.com', json_encode($entries));
    }

    public function test_a_wrong_second_factor_code_is_logged(): void
    {
        $this->user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');
        Filament::setCurrentPanel('admin');

        Livewire::test(Filament::getPanel('admin')->getLoginRouteAction())
            ->fillForm(['email' => $this->user->email, 'password' => 'password'])
            ->call('authenticate')
            ->set('data.multiFactor.app.code', '000000')
            ->call('authenticate')
            ->assertHasErrors();

        $this->assertGuest();
        $this->assertSame([[$this->company->id, $this->user->id, 'ingreso fallido']],
            array_map(fn (array $e) => [$e['empresa_id'], $e['user_id'], $e['accion']], $this->accessEntries()));
    }

    public function test_downloading_the_signed_xml_is_logged(): void
    {
        Storage::fake('local');
        $this->actingAs($this->user);
        $document = app(EmisionService::class)->emitir($this->document());
        Storage::disk('local')->put(GiorProvider::ruta($document, 'xml'), '<xml/>');

        $this->get("/comprobantes/{$document->id}/xml")->assertOk();

        $this->assertDatabaseHas('bitacora', ['empresa_id' => $this->company->id, 'user_id' => $this->user->id,
            'accion' => 'descargó', 'modelo_id' => $document->id]);
    }

    public function test_the_session_cookie_is_secure_by_default_in_production_only(): void
    {
        $this->assertStringContainsString("env('SESSION_SECURE_COOKIE', env('APP_ENV', 'production') === 'production')",
            file_get_contents(config_path('session.php')));
    }
}
