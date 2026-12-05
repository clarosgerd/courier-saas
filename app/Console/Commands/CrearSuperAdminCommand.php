<?php

namespace App\Console\Commands;

use App\Models\SuperAdmin;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Crea (o restablece) un super admin de StageBACK (admin.{dominio}): el primer acceso después de
 * instalar la plataforma. Muestra la contraseña generada una sola vez.
 */
class CrearSuperAdminCommand extends Command
{
    protected $signature = 'stageback:crear-admin
        {email : Correo del super admin}
        {--nombre=Administrador : Nombre visible}
        {--restablecer : Si ya existe, le genera una contraseña nueva}';

    protected $description = 'Crea un super admin de StageBACK y muestra su contraseña';

    public function handle(): int
    {
        $email = mb_strtolower(trim($this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('El correo no es válido.');

            return self::FAILURE;
        }
        $existente = SuperAdmin::where('email', $email)->first();
        if ($existente && ! $this->option('restablecer')) {
            $this->error("Ya existe el super admin {$email}: usá --restablecer para generarle otra contraseña.");

            return self::FAILURE;
        }
        $password = Str::password(20);
        $admin = $existente ?? new SuperAdmin(['email' => $email]);
        $admin->fill(['name' => $existente?->name ?? $this->option('nombre'), 'password' => $password])->save();

        $this->info(($existente ? 'Contraseña restablecida' : 'Super admin creado').": {$email}");
        $this->line("  Contraseña: {$password}");
        $this->line('  Entrá a StageBACK y cambiala; no se vuelve a mostrar.');

        return self::SUCCESS;
    }
}
