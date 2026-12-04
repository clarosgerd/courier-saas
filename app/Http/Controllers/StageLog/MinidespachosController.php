<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Ruta;
use App\Support\Log\Minidespachos;
use App\Support\Log\ModoSimplificado;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * StageLOG · LOG-18 Armado de minidespachos de reparto: el día anterior, separar lo que cada mensajero
 * llevará por zona y vehículo.
 *
 * Lista de los minidespachos del día (mensajero, vehículo, zona, paradas, piezas, peso y volumen
 * frente a la capacidad del vehículo, estado y, al día siguiente, cómo lo recibió el mensajero).
 * Armado: lectura pieza por pieza (verde si es de esa ruta, ámbar "Va al minidespacho de Luis
 * Choque" si es de otra), con la ubicación sugerida en la zona de reparto. "Marcar listo" e
 * "Imprimir minidespacho".
 */
#[Group('LOG-18 Minidespachos de reparto', weight: 18)]
class MinidespachosController extends Controller
{
    public function __construct(private Minidespachos $md) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    #[QueryParameter('fecha', type: 'string', description: 'Y-m-d. Default mañana.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer'], 'fecha' => ['nullable', 'date_format:Y-m-d']]);
        $fecha = $f['fecha'] ?? now()->setTimezone('America/La_Paz')->addDay()->toDateString();

        return response()->json(['data' => $this->md->lista((int) $f['sucursal_id'], $fecha), 'meta' => ['fecha' => $fecha]]);
    }

    /** Abre (o devuelve) el minidespacho de reparto de una ruta. */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['ruta_id' => ['required', 'integer', 'exists:ruta,id']]);
        $ruta = Ruta::findOrFail($d['ruta_id']);
        $this->exigirPermisoEnSucursal($request, 'almacen.operar', $ruta->sucursal_id);

        return response()->json(['data' => $this->detalle($this->md->deRuta($ruta))], 201);
    }

    public function show(int $minidespacho): JsonResponse
    {
        return response()->json(['data' => $this->detalle($this->md->obtener($minidespacho, 'REPARTO'))]);
    }

    /** Una pieza leída al armar (OK, AJENA, DUPLICADA o DESCONOCIDA). */
    public function leer(Request $request, int $minidespacho): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:40']]);
        $m = $this->md->obtener($minidespacho, 'REPARTO');

        return response()->json(['data' => $this->md->armar($m, $d['codigo'], $request->user()) + ['minidespacho' => $this->detalle($this->md->obtener($m->id))]]);
    }

    public function quitar(Request $request, int $minidespacho): JsonResponse
    {
        $d = $request->validate(['pieza_id' => ['required', 'uuid']]);
        $m = $this->md->obtener($minidespacho, 'REPARTO');
        $this->md->quitar($m, $d['pieza_id']);

        return response()->json(['data' => $this->detalle($this->md->obtener($m->id))]);
    }

    /** "Marcar listo". */
    public function listo(Request $request, int $minidespacho): JsonResponse
    {
        return response()->json(['data' => $this->detalle($this->md->listo($this->md->obtener($minidespacho, 'REPARTO'), $request->user()))]);
    }

    /** "Entrego N bultos": conteo al entregar el minidespacho al mensajero (antes de que lo reciba). */
    public function conteo(Request $request, int $minidespacho, ModoSimplificado $simple): JsonResponse
    {
        $d = $request->validate(['contado' => ['required', 'integer', 'min:0', 'max:100000']]);

        return response()->json(['data' => $simple->contarMinidespacho($this->md->obtener($minidespacho, 'REPARTO'), 'SALIDA', (int) $d['contado'], $request->user())]);
    }

    /** "Imprimir minidespacho" (carta): cabecera, paradas con sus piezas y cobros, totales y firmas. */
    public function pdf(int $minidespacho): Response
    {
        $m = $this->md->obtener($minidespacho);
        $j = $this->md->json($m, true);
        $paradas = DB::table('minidespacho_item as i')->join('pieza', 'pieza.id', '=', 'i.pieza_id')->join('guia', 'guia.id', '=', 'pieza.guia_id')
            ->leftJoin('tarea', fn ($q) => $q->on('tarea.guia_id', '=', 'guia.id')->where('tarea.ruta_id', '=', $m->ruta_id ?? 0))
            ->where('i.minidespacho_id', $m->id)->orderBy('tarea.orden')->orderBy('pieza.codigo')
            ->get(['tarea.orden', 'guia.numero', 'guia.destinatario', 'guia.modalidad_pago', 'guia.importe_total', 'guia.monto_cod', 'pieza.codigo', 'pieza.peso_kg'])
            ->groupBy('numero');
        $pdf = Pdf::loadView('pdf.minidespacho', ['m' => $j, 'paradas' => $paradas, 'empresa' => tenant('name') ?? config('app.name')])->setPaper('letter');

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="minidespacho-'.$j['codigo'].'.pdf"']);
    }

    private function detalle(object $m): array
    {
        $j = $this->md->json($m, true);
        $en = collect($j['items'])->pluck('pieza_id')->all();

        return $j + ['pendientes' => $m->ruta_id ? $this->md->esperadasRuta($m->ruta_id)->reject(fn ($p) => in_array($p->id, $en, true))
            ->map(fn ($p) => ['pieza_id' => $p->id, 'codigo' => $p->codigo, 'guia' => $p->guia->numero])->values() : []];
    }
}
