<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Models\Dispositivo;
use App\Support\Calendario\Calendario;
use App\Support\Mensajero\CierreJornada;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * StageMESSENGER · MSG-16 Cierre de jornada y MSG-18 Sincronización.
 *
 * Cierre: `GET /mensajero/cierre` (pendientes, progreso de la descarga, efectivo por concepto y
 * vehículo); `POST /mensajero/cierre/descarga` por cada pieza que deja en la oficina; `POST
 * /mensajero/cierre/cerrar` con los motivos de lo no leído, el kilometraje final (y foto) y el efectivo
 * que entrega (por denominación) → resumen del día y arqueo "Esperando confirmación de caja".
 *
 * Sincronización: `GET /mensajero/sincronizacion` dice qué recibió el servidor del celular hoy (para
 * comparar con lo que tiene en cola) y la última vez que sincronizó.
 */
#[Group('MSG-16/18 Cierre de jornada y sincronización', weight: 16)]
class CierreController extends Controller
{
    public function __construct(private CierreJornada $cierre) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->cierre->estado($this->cierre->jornada($request->user()))]);
    }

    /** Paso 2: una pieza dejada en la oficina (OK, DUPLICADA, AJENA o DESCONOCIDA). */
    public function descarga(Request $request): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:40'], 'observacion' => ['nullable', 'string', 'max:500']]);
        $j = $this->cierre->jornada($request->user());
        $r = $this->cierre->leer($j, $request->user(), $d['codigo'], $d['observacion'] ?? null);

        return response()->json(['data' => $r + $this->cierre->estado($j)]);
    }

    /**
     * "Cerrar jornada" (multipart si va la `foto_tablero`). `faltantes` = [{pieza_id, motivo}] de lo no
     * leído; efectivo: `denominaciones` ({"200": 1, "50": 2, "monedas": 3.5}) o `importe_entregado`.
     */
    public function cerrar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'km_fin' => ['required', 'integer', 'min:0', 'max:9999999'], 'foto_tablero' => ['nullable', 'image', 'max:8192'],
            'importe_entregado' => ['nullable', 'numeric', 'min:0'],
            'denominaciones' => ['nullable', 'array'], 'denominaciones.*' => ['numeric', 'min:0'],
            'observaciones' => ['nullable', 'string', 'max:500'],
            'faltantes' => ['sometimes', 'array'], 'faltantes.*.pieza_id' => ['required', 'uuid'], 'faltantes.*.motivo' => ['required', 'string', 'max:200'],
        ]);
        if (isset($d['denominaciones']) && array_diff(array_keys($d['denominaciones']), CierreJornada::DENOMINACIONES)) {
            abort(response()->json(['message' => 'Denominaciones válidas: '.implode(', ', CierreJornada::DENOMINACIONES).'.', 'errors' => ['denominaciones' => ['Denominación desconocida.']]], 422));
        }
        $j = $this->cierre->jornada($request->user());
        $resumen = $this->cierre->cerrar($j, $request->user(), $d, collect($d['faltantes'] ?? [])->pluck('motivo', 'pieza_id')->all(), $request->file('foto_tablero'));

        return response()->json(['data' => $resumen]);
    }

    /** MSG-18: lo que el servidor recibió hoy de este mensajero y su celular. */
    public function sincronizacion(Request $request): JsonResponse
    {
        $u = $request->user();
        $desde = now()->setTimezone('America/La_Paz')->startOfDay()->utc()->format('Y-m-d H:i:s');
        $disp = $request->hasHeader('X-Dispositivo') ? Dispositivo::where('identificador', (string) $request->header('X-Dispositivo'))->where('user_id', $u->id)->first() : null;
        $ultimo = fn (string $tabla, string $col, string $userCol = 'user_id') => DB::table($tabla)->where($userCol, $u->id)->max($col);
        $eventos = DB::table('evento_tracking')->where('user_id', $u->id)->where('registrado_en', '>=', $desde);

        return response()->json(['data' => [
            'hora_servidor' => now()->toIso8601String(),
            'dispositivo' => $disp ? ['identificador' => $disp->identificador, 'estado' => $disp->estado] : null,
            /** La última vez que llegó algo del celular. */
            'ultima_sincronizacion' => collect([$ultimo('posicion_mensajero', 'recibido_en'), $ultimo('evento_tracking', 'registrado_en'), $ultimo('lectura', 'leido_en')])
                ->filter()->map(fn ($v) => Calendario::local($v, 'Y-m-d H:i:s'))->max(),
            'recibido_hoy' => [
                'eventos' => (clone $eventos)->count(),
                'evidencias' => (clone $eventos)->whereNotNull('referencia')->count(),
                'lecturas' => DB::table('lectura')->where('user_id', $u->id)->where('leido_en', '>=', $desde)->count(),
                'posiciones' => DB::table('posicion_mensajero')->where('user_id', $u->id)->where('recibido_en', '>=', $desde)->count(),
                'mensajes_chat' => DB::table('chat_mensaje')->where('autor_id', $u->id)->where('autor_tipo', 'MENSAJERO')->where('enviado_en', '>=', $desde)->count(),
            ],
            'jornada_abierta' => DB::table('jornada')->where('user_id', $u->id)->where('estado', 'ABIERTA')->exists(),
        ]]);
    }
}
