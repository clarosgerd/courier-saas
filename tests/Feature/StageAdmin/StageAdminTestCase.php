<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Base de las pruebas de la API StageADMIN: una empresa con su admin y login por token. */
abstract class StageAdminTestCase extends TestCase
{
    use CreatesTenants;

    protected Tenant $tenant;

    protected string $base;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    /**
     * Fija el reloj al mediodía de hoy en Bolivia. Para pruebas que arman fechas con now() (UTC):
     * entre las 20:00 y las 24:00 de La Paz el día UTC ya es mañana y no coincide con el "hoy" de negocio.
     */
    protected function aMediodiaEnBolivia(): void
    {
        $this->travelTo(now('America/La_Paz')->setTime(12, 0)->utc());
    }

    protected function empresa(string $id): void
    {
        $this->tenant = $this->createTenant($id);
        $this->base = "http://{$id}.courier-saas.test/api";
    }

    /** Crea un usuario en la BD de la empresa y devuelve su id. */
    protected function usuario(string $email, string $role = 'admin', array $extra = []): int
    {
        $id = $this->tenant->run(fn () => User::create([
            'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => 'Clave2026x', 'role' => $role,
        ] + $extra)->id);
        tenancy()->end();

        return $id;
    }

    /** Token de API (POST /api/login), con los guards limpios para que cada llamada se autentique de nuevo. */
    protected function token(string $email, string $password = 'Clave2026x'): string
    {
        Auth::forgetGuards();

        return $this->postJson("{$this->base}/login", ['email' => $email, 'password' => $password])->assertOk()->json('token');
    }

    protected function como(string $token): static
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }
}
