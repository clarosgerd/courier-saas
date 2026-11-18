<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Stancl\Tenancy\Database\Models\Domain;

/**
 * T04 del plan: "comando para crear tenants de prueba". Un alta real (BD
 * aislada, migrada y con PostGIS via el listener de TenancyServiceProvider) sin
 * tener que repetir a mano lo que hoy hace tests/Concerns/CreatesTenants.php --
 * pensado para QA/desarrollo, no para el onboarding de un cliente real pagando
 * (eso es T39, con subdominio SSL y admin inicial).
 */
class CrearTenantPruebaCommand extends Command
{
    protected $signature = 'tenants:crear-prueba
        {id : Identificador unico del tenant (ej. empresa-acme)}
        {--dominio= : Dominio completo; por defecto {id}.courier-saas.test}';

    protected $description = 'Crea un tenant de prueba real (BD Postgres aislada + migrada) para QA/desarrollo';

    public function handle(): int
    {
        $id = $this->argument('id');

        if (! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $id)) {
            $this->error('El id solo puede tener minusculas, numeros y guiones (ej. empresa-acme).');

            return self::FAILURE;
        }

        if (Tenant::find($id)) {
            $this->error("Ya existe un tenant con id '{$id}'.");

            return self::FAILURE;
        }

        $dominio = $this->option('dominio') ?: "{$id}.courier-saas.test";

        if (Domain::where('domain', $dominio)->exists()) {
            $this->error("El dominio '{$dominio}' ya esta en uso por otro tenant.");

            return self::FAILURE;
        }

        $tenant = Tenant::create(['id' => $id]);
        $tenant->domains()->create(['domain' => $dominio]);

        $this->info("Tenant '{$id}' creado.");
        $this->line("  Dominio: {$dominio}");
        $this->line('  Base de datos: tenant_'.$id);

        return self::SUCCESS;
    }
}
