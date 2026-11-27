<?php

namespace App\Console\Commands;

use App\Support\Log\PosicionesMensajero;
use Illuminate\Console\Command;

/** Borra las posiciones de mensajeros de más de N días (por empresa: `tenants:run posiciones:depurar`). */
class DepurarPosicionesCommand extends Command
{
    protected $signature = 'posiciones:depurar {--dias=30 : Se conservan los últimos N días}';

    protected $description = 'Borra el historial de posiciones GPS de los mensajeros más viejo que N días.';

    public function handle(PosicionesMensajero $gps): int
    {
        $this->info('Posiciones borradas: '.$gps->depurar(max(1, (int) $this->option('dias'))));

        return self::SUCCESS;
    }
}
