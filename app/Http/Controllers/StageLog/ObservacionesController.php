<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Guia;
use App\Models\Pieza;
use App\Support\Log\Observaciones;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-17 Envíos observados y división de guías: resolver los envíos mal confeccionados
 * antes de que salgan de la oficina de origen.
 *
 * Bandeja con guía, pieza, tipo, quién la reportó, foto, cliente, hace cuánto y estado ("Nueva
 * observación" para lo que detecta la oficina). Detalle con la foto, la nota de voz y las piezas.
 * "Dividir guía": vista previa "Antes → Después" con las tarifas nuevas y la diferencia; al confirmar
 * se crea la guía nueva, se regeneran los stickers de ambas y el cliente recibe un WhatsApp con los dos
 * números. Otras: reclasificar la guía completa, sin cambios, retener o devolver al remitente.
 */
#[Group('LOG-17 Envíos observados', weight: 17)]
class ObservacionesController extends Controller
{
    public function __construct(private Observaciones $obs) {}

    #[QueryParameter('sucursal_id', type: 'int', description: 'Sucursal de origen de la guía.')]
    #[QueryParameter('tipo', type: 'string')]
    #[QueryParameter('estado', type: 'string', description: 'ABIERTA (default), RESUELTA o ANULADA.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['nullable', 'integer'], 'tipo' => ['nullable', Rule::in(array_keys(Observaciones::TIPOS))],
            'estado' => ['nullable', Rule::in(['ABIERTA', 'RESUELTA', 'ANULADA'])]]);
        $lista = $this->obs->bandeja($f['sucursal_id'] ?? null, $f['tipo'] ?? null, $f['estado'] ?? 'ABIERTA');

        return response()->json(['data' => $lista, 'meta' => ['abiertas' => $lista->where('estado', 'ABIERTA')->count()]]);
    }

    /** "Nueva observación" de la oficina (lo que detecta al recibir). */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:40'], 'tipo' => ['required', Rule::in(array_keys(Observaciones::TIPOS))],
            'detalle' => ['required', 'string', 'max:1000'], 'foto' => ['nullable', 'image', 'max:8192']]);
        $p = Pieza::leida($d['codigo'])->first() ?? throw ValidationException::withMessages(['codigo' => 'Código desconocido.']);
        $o = $this->obs->crear($p, 'LOG', $d['tipo'], $d['detalle'], $request->file('foto'), $request->user());

        return response()->json(['data' => $this->obs->json($o, true)], 201);
    }

    /** Detalle: foto, detalle y nota de voz, y la guía con sus piezas. */
    public function show(int $observacion): JsonResponse
    {
        return response()->json(['data' => $this->obs->json($this->obs->obtener($observacion), true)]);
    }

    public function foto(int $observacion)
    {
        return Observaciones::archivo($this->obs->obtener($observacion)->foto_url);
    }

    public function notaVoz(int $observacion)
    {
        return Observaciones::archivo($this->obs->obtener($observacion)->nota_voz_url);
    }

    /** Vista previa "Antes → Después" de dividir la guía (sin guardar). */
    public function vistaDivision(Request $request, int $observacion): JsonResponse
    {
        $d = $this->validarDivision($request, false);
        $o = $this->obs->obtener($observacion);

        return response()->json(['data' => $this->obs->previsualizar(Guia::with('piezas')->findOrFail($o->guia_id), $d['piezas'], $d['tipo_envio'] ?? null)]);
    }

    /** "Dividir guía": las piezas marcadas pasan a una guía nueva (con el tipo de envío elegido). */
    public function dividir(Request $request, int $observacion): JsonResponse
    {
        $d = $this->validarDivision($request, true);
        $o = $this->abierta($observacion);
        $r = $this->obs->dividir(Guia::with('piezas')->findOrFail($o->guia_id), $d['piezas'], $d['tipo_envio'] ?? null, $d['motivo'], $request->user(), $o);
        $guia = fn (Guia $g) => ['id' => $g->id, 'numero' => $g->numero, 'piezas' => $g->piezas->sortBy('nro_pieza')->pluck('codigo')->values(),
            'importe_total' => (float) $g->importe_total, 'etiqueta_url' => route('tenant.shipments.label', $g)];

        return response()->json(['data' => ['original' => $guia($r['original']), 'nueva' => $guia($r['nueva']), 'diferencia' => $r['diferencia'],
            /** Qué pasó con la plata: traspasado a la nueva, a cobrar al entregar o saldo a favor (cuenta corriente). */
            'cobros' => $r['cobros'],
            'observacion' => $this->obs->json($this->obs->obtener($o->id))]], 201);
    }

    /** Reclasificar la guía completa (todas sus piezas cambian de tipo de envío). */
    public function reclasificar(Request $request, int $observacion): JsonResponse
    {
        $d = $request->validate(['tipo_envio' => ['required', 'string', Rule::exists('tipo_envio', 'codigo')], 'motivo' => ['required', 'string', 'max:300']]);
        $o = $this->abierta($observacion);
        $r = $this->obs->reclasificar(Guia::findOrFail($o->guia_id), $d['tipo_envio'], $d['motivo'], $request->user(), $o);

        return response()->json(['data' => ['guia' => ['numero' => $r['guia']->numero, 'importe_total' => (float) $r['guia']->importe_total], 'diferencia' => $r['diferencia'],
            'cobros' => $r['cobros'],
            'observacion' => $this->obs->json($this->obs->obtener($o->id))]]);
    }

    /** Sin cambios, retener o devolver al remitente (con motivo). */
    public function resolver(Request $request, int $observacion): JsonResponse
    {
        $d = $request->validate(['resolucion' => ['required', Rule::in(['SIN_CAMBIO', 'RETENIDA', 'DEVUELTA'])], 'motivo' => ['required', 'string', 'max:300']]);

        return response()->json(['data' => $this->obs->json($this->obs->cerrar($this->obs->obtener($observacion), $d['resolucion'], $d['motivo'], $request->user()), true)]);
    }

    /** Guías retenidas (de una sucursal de origen): no viajan hasta liberarlas. */
    #[QueryParameter('sucursal_id', type: 'int', description: 'Sucursal de origen de la guía.')]
    public function retenidas(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['nullable', 'integer']]);

        return response()->json(['data' => $this->obs->retenidas($f['sucursal_id'] ?? null)]);
    }

    /** "Liberar" la guía que se retuvo con esta observación: vuelve a poder consolidarse y despacharse. */
    public function liberar(Request $request, int $observacion): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:300']]);
        $o = $this->obs->obtener($observacion);
        $g = $this->obs->liberar(Guia::findOrFail($o->guia_id), $d['motivo'], $request->user());

        return response()->json(['data' => ['guia' => ['id' => $g->id, 'numero' => $g->numero, 'retenida' => false], 'observacion' => $this->obs->json($this->obs->obtener($o->id))]]);
    }

    private function validarDivision(Request $request, bool $conMotivo): array
    {
        return $request->validate(['piezas' => ['required', 'array', 'min:1'], 'piezas.*' => ['uuid'], 'tipo_envio' => ['nullable', 'string', Rule::exists('tipo_envio', 'codigo')],
            'motivo' => [$conMotivo ? 'required' : 'nullable', 'string', 'max:300']]);
    }

    private function abierta(int $id): object
    {
        $o = $this->obs->obtener($id);
        $o->estado === 'ABIERTA' ?: throw ValidationException::withMessages(['observacion' => 'La observación ya está resuelta.']);

        return $o;
    }
}
