<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Models\Jornada;
use App\Models\Tarea;
use App\Support\Calendario\Calendario;
use App\Support\Mensajero\TareasMensajero;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-03 Tablero del día, MSG-06 Rutero y MSG-07 Detalle de parada.
 *
 * - `GET /mensajero/hoy`: jornada, resumen (Entregas, Recojos, Completadas, Fallidas y progreso),
 *   pestañas Entregas y Recojos, avisos en línea (cambios del destinatario) y efectivo cobrado hoy.
 * - `GET /mensajero/ruta`: el rutero (paradas en orden con ETA, ventana y las en riesgo).
 * - `GET /mensajero/tareas/{tarea}`: detalle de la parada (contacto, dirección completa con nota de voz
 *   y foto de fachada, instrucciones, persona autorizada, piezas y montos a cobrar).
 * - Reordenar a mano (con motivo), "Recalcular ruta" y "Entendido" en un aviso.
 *
 * Las acciones aceptan `Idempotency-Key` (la app reintenta su cola al recuperar señal).
 */
#[Group('MSG-03/06/07 Tablero, rutero y paradas', weight: 3)]
class TareasController extends Controller
{
    public function __construct(private TareasMensajero $tareas) {}

    public function hoy(Request $request): JsonResponse
    {
        $u = $request->user();
        $lista = $this->tareas->tareas($u);
        $jornada = Jornada::where('user_id', $u->id)->where('estado', 'ABIERTA')->latest('id')->first();
        $tarjetas = $lista->map(fn (Tarea $t) => $this->tareas->tarjeta($t));

        return response()->json(['data' => [
            'fecha' => TareasMensajero::hoy(),
            'jornada' => $jornada ? ['id' => $jornada->id, 'vehiculo_id' => $jornada->vehiculo_id, 'sucursal_id' => $jornada->sucursal_id,
                'inicio' => Calendario::localONull($jornada->getRawOriginal('inicio')) ?? ''] : null,
            'resumen' => $this->tareas->resumen($lista),
            'entregas' => $tarjetas->where('tipo', 'ENTREGA')->values(),
            'recojos' => $tarjetas->where('tipo', 'RECOJO')->values(),
            /** Tarjetas ámbar con botón "Entendido". */
            'avisos' => $this->tareas->avisos($lista),
            /** Efectivo cobrado hoy (visible en el menú). */
            'efectivo_del_dia' => $jornada ? round((float) DB::table('pago')->where('jornada_id', $jornada->id)->where('medio', 'EFECTIVO')->where('estado', 'CONFIRMADO')->sum('importe'), 2) : 0.0,
        ]]);
    }

    /** Rutero: la ruta publicada de hoy con sus paradas en orden. */
    public function ruta(Request $request): JsonResponse
    {
        $ruta = $this->tareas->rutaDeHoy($request->user());
        if (! $ruta) {
            return response()->json(['data' => null]);
        }
        $paradas = Tarea::with('guia')->where('ruta_id', $ruta->id)->where('estado', '<>', 'CANCELADA')->orderBy('orden')->get();

        return response()->json(['data' => [
            'id' => $ruta->id, 'fecha' => $ruta->fecha->toDateString(),
            'km' => $ruta->distancia_km !== null ? (float) $ruta->distancia_km : null, 'duracion_min' => $ruta->duracion_min,
            'paradas' => $paradas->map(fn (Tarea $t) => $this->tareas->tarjeta($t))->values(),
            /** La próxima parada (botón "Navegar"). */
            'siguiente' => optional($paradas->firstWhere(fn ($t) => in_array($t->estado, TareasMensajero::ACTIVA, true)))->id,
        ]]);
    }

    public function show(Request $request, int $tarea): JsonResponse
    {
        return response()->json(['data' => $this->tareas->detalle($this->propia($request, $tarea))]);
    }

    /** Reordenar a mano: todas las paradas pendientes en el orden nuevo, con motivo. */
    public function reordenar(Request $request): JsonResponse
    {
        $d = $request->validate(['tarea_ids' => ['required', 'array', 'min:1'], 'tarea_ids.*' => ['integer', 'distinct'], 'motivo' => ['required', 'string', 'max:300']]);
        $ruta = $this->rutaPropia($request);
        $this->tareas->reordenar($ruta, $request->user(), $d['tarea_ids'], $d['motivo']);

        return $this->ruta($request);
    }

    /** "Recalcular ruta" desde donde está ahora. */
    public function recalcular(Request $request): JsonResponse
    {
        $this->tareas->recalcular($this->rutaPropia($request), $request->user());

        return $this->ruta($request);
    }

    /** "Entendido" en un aviso de cambio del destinatario. */
    public function entendido(Request $request, int $tarea): JsonResponse
    {
        $t = $this->propia($request, $tarea);
        $this->tareas->entendido($t);

        return $this->hoy($request);
    }

    private function propia(Request $request, int $id): Tarea
    {
        $t = Tarea::with(['guia', 'solicitud.cliente'])->where('user_id', $request->user()->id)->find($id);
        if (! $t) {
            abort(response()->json(['message' => 'Esa tarea no es tuya.', 'codigo' => 'NO_ES_TUYA'], 404));
        }

        return $t;
    }

    private function rutaPropia(Request $request)
    {
        return $this->tareas->rutaDeHoy($request->user())
            ?? throw ValidationException::withMessages(['ruta' => 'Hoy no tenés una ruta publicada.']);
    }
}
