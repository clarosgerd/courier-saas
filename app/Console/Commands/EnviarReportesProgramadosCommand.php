<?php

namespace App\Console\Commands;

use App\Actions\Reportes\EnviarReporteProgramadoAction;
use App\Models\ReporteProgramado;
use App\Support\Calendario\Calendario;
use Illuminate\Console\Command;

/**
 * ADM-17 -- manda los reportes programados que corresponden hoy. Corre DENTRO de una empresa: se
 * programa como `tenants:run reportes:enviar-programados` (routes/console.php), igual que logs:archive.
 */
class EnviarReportesProgramadosCommand extends Command
{
    protected $signature = 'reportes:enviar-programados';

    protected $description = 'Envía por correo los reportes programados de StageADMIN que corresponden hoy (por empresa).';

    public function handle(EnviarReporteProgramadoAction $accion): int
    {
        if (! tenancy()->initialized) {
            $this->error('Correlo por empresa: php artisan tenants:run reportes:enviar-programados');

            return self::FAILURE;
        }

        $hoy = Calendario::dia();
        $enviados = $fallidos = 0;
        ReporteProgramado::where('activo', true)->get()
            ->filter(fn (ReporteProgramado $p) => $p->corresponde($hoy))
            ->each(function (ReporteProgramado $p) use ($accion, $hoy, &$enviados, &$fallidos) {
                $accion->enviar($p, $hoy) ? $enviados++ : $fallidos++;
            });

        $this->info(tenant('id').": {$enviados} enviado(s), {$fallidos} con error.");

        return self::SUCCESS;
    }
}
