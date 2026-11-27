<?php

namespace App\Console\Commands;

use App\Support\Log\RecojosLog;
use Illuminate\Console\Command;

/** Genera los recojos fijos del día (ventanas FIJO de los clientes) que falten (por empresa: `tenants:run`). */
class GenerarRecojosProgramadosCommand extends Command
{
    protected $signature = 'recojos:generar-programados {--fecha= : Día (Y-m-d, La Paz); default hoy}';

    protected $description = 'Crea las solicitudes de recojo de las ventanas fijas de los clientes para el día.';

    public function handle(RecojosLog $recojos): int
    {
        $fecha = $this->option('fecha') ?: now()->setTimezone('America/La_Paz')->toDateString();
        $this->info("Recojos programados generados para {$fecha}: ".$recojos->generarProgramados($fecha));

        return self::SUCCESS;
    }
}
