<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Support\Log\Minidespachos;
use App\Support\Log\ModoSimplificado;
use App\Support\Log\Observaciones;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageLOG · LOG-19 Recepción de mensajeros (minidespacho de recolección), en la playa de descarga.
 *
 * "Por recibir": los minidespachos que armaron los mensajeros al cerrar la jornada (MSG-16), con
 * piezas recogidas, devueltas, observadas y el efectivo declarado. Teórica ("Recibir todo") o física
 * (lectura una a una: esperado, leído, diferencia); "Observar" una pieza; "Escribir número" para las
 * que no se pueden escanear (con 3 o más dígitos, las de ese mensajero ese día). "Cerrar recepción":
 * lo recibido pasa al almacén, lo que falta queda como excepción y el efectivo sigue pendiente de
 * confirmación en ADM-11.
 */
#[Group('LOG-19 Recepción de mensajeros', weight: 19)]
class DescargasController extends Controller
{
    public function __construct(private Minidespachos $md) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    #[QueryParameter('fecha', type: 'string', description: 'Y-m-d de los ya recibidos. Default hoy.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer'], 'fecha' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json(['data' => $this->md->porRecibir((int) $f['sucursal_id'], $f['fecha'] ?? now()->setTimezone('America/La_Paz')->toDateString())]);
    }

    public function show(int $minidespacho): JsonResponse
    {
        return response()->json(['data' => $this->md->json($this->md->obtener($minidespacho, 'RECOLECCION'), true)]);
    }

    /** "Recibo N bultos": conteo en la playa antes de recibir (obligatorio para "Recibir todo" en una sucursal simplificada). */
    public function conteo(Request $request, int $minidespacho, ModoSimplificado $simple): JsonResponse
    {
        $d = $request->validate(['contado' => ['required', 'integer', 'min:0', 'max:100000']]);

        return response()->json(['data' => $simple->contarMinidespacho($this->md->obtener($minidespacho, 'RECOLECCION'), 'LLEGADA', (int) $d['contado'], $request->user())]);
    }

    /** Teórica: "Recibir todo". */
    public function recibirTodo(Request $request, int $minidespacho): JsonResponse
    {
        $m = $this->md->recibirTodo($this->md->obtener($minidespacho, 'RECOLECCION'), $request->user());

        return response()->json(['data' => $this->md->json($m, true)]);
    }

    /** Física: una pieza leída, o confirmada por sus dígitos (`pieza_id`). */
    public function leer(Request $request, int $minidespacho): JsonResponse
    {
        $d = $request->validate(['codigo' => ['nullable', 'required_without:pieza_id', 'string', 'max:40'], 'pieza_id' => ['nullable', 'uuid']]);
        $m = $this->md->obtener($minidespacho, 'RECOLECCION');
        $r = $this->md->recibir($m, $d['codigo'] ?? null, $d['pieza_id'] ?? null, $request->user());

        return response()->json(['data' => $r + ['minidespacho' => $this->md->json($this->md->obtener($m->id), true)]]);
    }

    /** "Escribir número": las piezas del mensajero de ese día que terminan en esos dígitos. */
    #[QueryParameter('digitos', type: 'string', required: true, example: '346')]
    public function buscar(Request $request, int $minidespacho): JsonResponse
    {
        $d = $request->validate(['digitos' => ['required', 'string', 'max:20']]);

        return response()->json(['data' => $this->md->buscar($this->md->obtener($minidespacho, 'RECOLECCION'), $d['digitos'])]);
    }

    /** "Observar" una pieza al leerla. */
    public function observar(Request $request, int $minidespacho): JsonResponse
    {
        $d = $request->validate(['pieza_id' => ['required', 'uuid'], 'observacion' => ['required', 'string', 'max:500'],
            'tipo' => ['nullable', Rule::in(array_keys(Observaciones::TIPOS))]]);
        $m = $this->md->obtener($minidespacho, 'RECOLECCION');
        $this->md->observar($m, $d['pieza_id'], $d['observacion'], $request->user(), $d['tipo'] ?? 'OTRO');

        return response()->json(['data' => $this->md->json($m, true)]);
    }

    /** "Cerrar recepción". */
    public function cerrar(Request $request, int $minidespacho): JsonResponse
    {
        return response()->json(['data' => $this->md->json($this->md->cerrar($this->md->obtener($minidespacho, 'RECOLECCION'), $request->user()), true)]);
    }
}
