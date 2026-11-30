<?php

namespace App\Support\Notificaciones;

use App\Models\Guia;
use App\Models\Notificacion;
use App\Models\Ruta;
use App\Models\Tarea;

/**
 * ADM-15 · Aviso "A 2 paradas": el WhatsApp al destinatario cuando al mensajero le quedan 2
 * entregas antes de la suya.
 *
 * Se evalúa al salir a ruta y cada vez que el mensajero cierra una parada (entregada o fallida):
 * de las entregas pendientes de la ruta en su orden, la tercera es la que está "a 2 paradas" (la
 * primera es la próxima). Una vez por guía y por día, solo con la ruta en curso y la guía en ruta
 * (RUT); sin plantilla aprobada no sale nada (como todo aviso de ADM-15).
 */
class AvisoDosParadas
{
    public const DISTANCIA = 2;

    public function __construct(private NotificadorGuia $notificador) {}

    /** @return string|null la guía avisada */
    public function evaluar(?int $rutaId): ?string
    {
        if (! $rutaId || Ruta::whereKey($rutaId)->value('estado') !== 'EN_CURSO') {
            return null;
        }
        $pendientes = Tarea::where('ruta_id', $rutaId)->where('tipo', 'ENTREGA')->whereNotNull('guia_id')
            ->whereIn('estado', ['PENDIENTE', 'ASIGNADA', 'EN_CAMINO'])->orderBy('orden')->orderBy('id')->pluck('guia_id')->unique()->values();
        $guiaId = $pendientes[self::DISTANCIA] ?? null;
        if (! $guiaId) {
            return null;
        }
        $hoy = now()->setTimezone('America/La_Paz')->startOfDay()->utc()->format('Y-m-d H:i:s');
        if (Notificacion::where('guia_id', $guiaId)->where('evento', 'A_2_PARADAS')->where('created_at', '>=', $hoy)->exists()) {
            return null;
        }
        $g = Guia::find($guiaId);
        if ($g?->estado !== 'RUT') {
            return null;
        }

        return $this->notificador->notificar($g, 'A_2_PARADAS') ? $g->id : null;
    }
}
