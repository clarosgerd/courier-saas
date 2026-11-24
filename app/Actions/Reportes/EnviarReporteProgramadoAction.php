<?php

namespace App\Actions\Reportes;

use App\Mail\ReporteAdjunto;
use App\Models\ReporteProgramado;
use App\Support\Reportes\CatalogoReportes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * ADM-17 -- genera el archivo de un reporte programado con el período que le toca y lo manda a sus
 * destinatarios. Si falla, queda el error en `ultimo_error` (visible en StageADMIN) y no se marca
 * como enviado: mañana vuelve a intentar si todavía corresponde.
 */
class EnviarReporteProgramadoAction
{
    public function enviar(ReporteProgramado $programado, Carbon $hoy): bool
    {
        $reporte = CatalogoReportes::buscar($programado->reporte);
        if (! $reporte) {
            $programado->update(['ultimo_error' => "El reporte '{$programado->reporte}' ya no existe."]);

            return false;
        }

        $periodo = $programado->periodo($hoy);
        $ruta = null;
        try {
            [$ruta, $nombre, $mime] = CatalogoReportes::exportar($reporte, [...($programado->filtros ?? []), ...$periodo], $programado->formato);
            Mail::to($programado->destinatarios)->send(new ReporteAdjunto((string) tenant('name'), $reporte->nombre(), $periodo, $ruta, $nombre, $mime));
            $programado->update(['ultimo_envio_en' => now(), 'ultimo_error' => null]);

            return true;
        } catch (\Throwable $e) {
            report($e);
            $programado->update(['ultimo_error' => mb_substr($e->getMessage(), 0, 1000)]);

            return false;
        } finally {
            if ($ruta && is_file($ruta)) {
                @unlink($ruta);
            }
        }
    }
}
