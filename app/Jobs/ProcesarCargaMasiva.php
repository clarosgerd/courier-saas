<?php

namespace App\Jobs;

use App\Models\CargaMasiva;
use App\Support\Cli\CargaMasivaCliente;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** StageCLI · CLI-13: crea las guías de una carga masiva confirmada (en la empresa de la carga). */
class ProcesarCargaMasiva implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public function __construct(public int $cargaId) {}

    public function handle(CargaMasivaCliente $cargas): void
    {
        $carga = CargaMasiva::find($this->cargaId);
        if ($carga && $carga->estado === 'PROCESANDO') {
            $cargas->procesar($carga);
        }
    }
}
