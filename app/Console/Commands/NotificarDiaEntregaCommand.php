<?php

namespace App\Console\Commands;

use App\Models\Guia;
use App\Models\Notificacion;
use App\Support\Calendario\Calendario;
use App\Support\Notificaciones\NotificadorGuia;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ADM-15 -- aviso "Día de entrega con ventana": la mañana del día, a los destinatarios de las guías
 * que se entregan hoy. Corre DENTRO de una empresa (`tenants:run notificaciones:dia-entrega`,
 * agendado 07:00). Se entrega hoy = tiene una tarea de ENTREGA en una ruta de hoy, o su ventana de
 * entrega empieza hoy; y no está entregada, anulada ni en devolución. Una sola vez por guía y día.
 * La ventana del mensaje es la de la tarea si la tiene; si no, la de la guía.
 */
class NotificarDiaEntregaCommand extends Command
{
    protected $signature = 'notificaciones:dia-entrega';

    protected $description = 'Avisa por WhatsApp a los destinatarios de las guías que se entregan hoy (por empresa).';

    public function handle(NotificadorGuia $notificador): int
    {
        if (! tenancy()->initialized) {
            $this->error('Correlo por empresa: php artisan tenants:run notificaciones:dia-entrega');

            return self::FAILURE;
        }

        $hoy = Calendario::dia();
        [$desde, $hasta] = [$hoy->copy()->startOfDay(), $hoy->copy()->addDay()->startOfDay()];

        // Ventana de la tarea de entrega de hoy (si hay varias, la primera).
        $tareas = DB::table('tarea')->join('ruta', 'ruta.id', '=', 'tarea.ruta_id')
            ->where('tarea.tipo', 'ENTREGA')->whereNotIn('tarea.estado', ['COMPLETADA', 'CANCELADA'])
            ->whereDate('ruta.fecha', $hoy->toDateString())->whereNotNull('tarea.guia_id')
            ->orderBy('tarea.ventana_desde')->get(['tarea.guia_id', 'tarea.ventana_desde', 'tarea.ventana_hasta'])
            ->unique('guia_id')->keyBy('guia_id');

        $guias = Guia::whereNotIn('estado', ['ENT', 'ANU', 'DEV'])
            ->where(fn ($q) => $q->whereIn('id', $tareas->keys())
                ->orWhere(fn ($w) => $w->where('ventana_desde', '>=', $desde)->where('ventana_desde', '<', $hasta)))
            ->whereNotIn('id', Notificacion::where('evento', 'DIA_ENTREGA')->where('created_at', '>=', $desde)->select('guia_id')->whereNotNull('guia_id'))
            ->get();

        $enviadas = 0;
        foreach ($guias as $guia) {
            $tarea = $tareas[$guia->id] ?? null;
            $ventana = $tarea && $tarea->ventana_desde && $tarea->ventana_hasta
                ? ['ventana' => $this->hora($tarea->ventana_desde).'–'.$this->hora($tarea->ventana_hasta)]
                : [];
            if ($notificador->notificar($guia, 'DIA_ENTREGA', $ventana)) {
                $enviadas++;
            }
        }

        $this->info(tenant('id').": {$enviadas} aviso(s) de día de entrega de {$guias->count()} guía(s).");

        return self::SUCCESS;
    }

    private function hora(string $valor): string
    {
        // Sin convertir de zona: la app escribe la hora "de reloj" y la base la devuelve igual (con el offset de su sesión).
        return Carbon::parse($valor)->format('H:i');
    }
}
