<?php

namespace App\Console\Commands;

use App\Mail\AlertasFlota;
use App\Models\User;
use App\Support\Flota\EstadoFlota;
use App\Support\ParametrosEmpresa;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * ADM-06 F2 -- resumen diario por correo de las alertas de la flota (EstadoFlota::alertas):
 * documentos vencidos o por vencer, mantenimientos que tocan y vehículos no aptos. Corre DENTRO de
 * una empresa (`tenants:run flota:avisar-alertas`, agendado 07:30). Lo reciben quienes gestionan
 * la flota: los admin y los usuarios de cualquier rol con el permiso `flota.gestionar`. Sin
 * alertas, o con `flota.aviso_diario` apagado, no manda nada.
 */
class AvisarAlertasFlotaCommand extends Command
{
    protected $signature = 'flota:avisar-alertas';

    protected $description = 'Manda por correo el resumen diario de alertas de la flota (por empresa).';

    public function handle(): int
    {
        if (! tenancy()->initialized) {
            $this->error('Correlo por empresa: php artisan tenants:run flota:avisar-alertas');

            return self::FAILURE;
        }
        if (! ParametrosEmpresa::valor('flota', 'aviso_diario')) {
            $this->info(tenant('id').': aviso diario de flota desactivado.');

            return self::SUCCESS;
        }

        $alertas = EstadoFlota::alertas();
        if ($alertas->isEmpty()) {
            $this->info(tenant('id').': sin alertas de flota.');

            return self::SUCCESS;
        }

        $roles = DB::table('rol_permiso')->join('rol', 'rol.id', '=', 'rol_permiso.rol_id')
            ->where('rol_permiso.permiso', 'flota.gestionar')->pluck('rol.codigo')->push('admin')->unique();
        $destinatarios = User::whereIn('role', $roles)->where('is_active', true)->whereNotNull('email')->pluck('email');
        foreach ($destinatarios as $email) {
            Mail::to($email)->queue(new AlertasFlota((string) (tenant('name') ?? tenant('id')), $alertas));
        }

        $this->info(tenant('id').": {$alertas->count()} alerta(s) a {$destinatarios->count()} destinatario(s).");

        return self::SUCCESS;
    }
}
