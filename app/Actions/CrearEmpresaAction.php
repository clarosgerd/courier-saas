<?php

namespace App\Actions;

use App\Models\Tenant;
use App\Models\User;
use App\Support\CatalogoCentralRegistry;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Stancl\Tenancy\Database\Models\Domain;

/**
 * StageBACK (T39 del Sheet, "Admin SaaS") -- alta real de una empresa: a
 * diferencia de `tenants:crear-prueba` (CLI, solo QA, no crea admin),
 * esto es lo que un `super_admin` haría para dar de alta un cliente real
 * pagando. `Tenant::create()` ya dispara, de forma síncrona
 * (`TenancyServiceProvider`), `CreateDatabase`+`MigrateDatabase` -- la BD
 * del tenant sale completa (esquema STAGE-CARGO + catálogos, sembrados
 * directo en las migraciones, sección 18 del .sql) antes de que esta
 * Action intente crear el admin adentro.
 */
class CrearEmpresaAction
{
    /**
     * El slug es el subdominio de la empresa ({slug}.courier-saas.test) -- estos los usa (o
     * puede usar) la propia plataforma: `admin` ya es StageBACK (routes/web.php).
     */
    public const SLUGS_RESERVADOS = ['admin', 'www', 'api', 'app', 'mail', 'soporte', 'stage', 'registro'];

    /**
     * @param  array{name: string, slug: string, admin_nombre: string, admin_email: string, plan_id?: ?int, status?: ?string, custom_domain?: ?string}  $data
     * @return array{tenant: Tenant, dominio: string, admin: User, password_temporal: string}
     */
    public function handle(array $data): array
    {
        $tenant = Tenant::create([
            'id' => $data['slug'],
            'name' => $data['name'],
            'slug' => $data['slug'],
            'plan_id' => $data['plan_id'] ?? null,
            'status' => $data['status'] ?? 'trial',
            'custom_domain' => $data['custom_domain'] ?? null,
        ]);

        $dominio = $data['slug'].'.'.parse_url(config('app.url'), PHP_URL_HOST);

        try {
            $tenant->domains()->create(['domain' => $dominio]);

            $passwordTemporal = Str::password(16);

            tenancy()->initialize($tenant);
            try {
                $admin = User::create([
                    'name' => $data['admin_nombre'],
                    'email' => $data['admin_email'],
                    'password' => $passwordTemporal,
                    'role' => 'admin',
                    'debe_cambiar_password' => true,
                ]);
            } finally {
                tenancy()->end();
            }

            // Sobrescribe los catálogos recién sembrados por la migración
            // (pueden haber quedado desactualizados respecto al maestro
            // central si alguien los editó desde StageBACK después de
            // escribirse esa migración) con el estado vigente de
            // central_db -- la empresa nueva nace ya sincronizada, sin
            // esperar el primer push manual.
            foreach (array_keys(CatalogoCentralRegistry::TIPOS) as $tipo) {
                (new SincronizarCatalogoCentralAction)->handle($tipo, $tenant);
            }
        } catch (\Throwable $e) {
            // No se puede "hacer rollback" de un CREATE DATABASE con una
            // transacción SQL -- si algo falla después de crear la BD del
            // tenant (dominio duplicado, admin inválido), se limpia a mano
            // para no dejar una empresa a medio dar de alta.
            Domain::where('domain', $dominio)->delete();
            $tenant->delete();

            throw $e;
        }

        return ['tenant' => $tenant, 'dominio' => $dominio, 'admin' => $admin, 'password_temporal' => $passwordTemporal];
    }

    /**
     * Reusada por `EmpresaController::store()` (API) y `Empresas\CrearWizard` (StageBACK Livewire).
     * Mensajes aparte (`messages()`) porque `slug.regex` necesita texto en español, no el genérico
     * de Laravel.
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::notIn(self::SLUGS_RESERVADOS), Rule::unique('tenants', 'id'), Rule::unique('tenants', 'slug')],
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            'status' => ['nullable', Rule::in(['trial', 'active', 'suspended'])],
            'custom_domain' => ['nullable', 'string', 'max:150'],
            'admin_nombre' => ['required', 'string', 'max:150'],
            'admin_email' => ['required', 'email', 'max:150'],
        ];
    }

    public static function messages(): array
    {
        return [
            'slug.regex' => 'El identificador solo puede tener minúsculas, números y guiones (ej. empresa-acme).',
            'slug.not_in' => 'Ese identificador está reservado por la plataforma, elegí otro.',
            'slug.unique' => 'Ese identificador ya lo usa otra empresa.',
        ];
    }
}
