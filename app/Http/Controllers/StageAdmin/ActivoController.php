<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Etiquetas\Activos;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-28 Activos: impresoras, lectores, celulares, balanzas y tabletas.
 *
 * Tabla con tipo, marca y modelo, serie, estado, asignado a, sucursal y si es de repuesto. Ficha con
 * el historial de movimientos. Acciones: asignar a un mensajero, recibir la devolución, enviar a
 * reparación, registrar pérdida y dar de baja. Indicador por mensajero y mes (etiquetas a mano,
 * stickers del kit, equipos perdidos) y repuestos por sucursal. Los pedidos de impresora de repuesto
 * de los mensajeros (MSG-22) se atienden asignándoles una.
 */
#[Group('ADM-28 Activos', weight: 28)]
class ActivoController extends Controller
{
    public function __construct(private Activos $activos) {}

    #[QueryParameter('tipo', type: 'string')]
    #[QueryParameter('estado', type: 'string')]
    #[QueryParameter('sucursal_id', type: 'int')]
    #[QueryParameter('user_id', type: 'int', description: 'Mensajero.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['tipo' => ['nullable', Rule::in(array_keys(Activos::TIPOS))], 'estado' => ['nullable', Rule::in(['DISPONIBLE', 'ASIGNADO', 'EN_REPARACION', 'PERDIDO', 'BAJA'])],
            'sucursal_id' => ['nullable', 'integer'], 'user_id' => ['nullable', 'integer']]);
        $lista = DB::table('activo')->when($f['tipo'] ?? null, fn ($q, $t) => $q->where('tipo', $t))->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->when($f['sucursal_id'] ?? null, fn ($q, $s) => $q->where('sucursal_id', $s))->when($f['user_id'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
            ->orderBy('tipo')->orderBy('serie')->get();

        return response()->json(['data' => $lista->map(fn ($a) => $this->activos->json($a))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['tipo' => ['required', Rule::in(array_keys(Activos::TIPOS))], 'serie' => ['required', 'string', 'max:60'], ...$this->reglas()]);

        return response()->json(['data' => $this->activos->json($this->activos->crear($d, $request->user()), true)], 201);
    }

    /** Ficha con el historial de movimientos. */
    public function show(int $activo): JsonResponse
    {
        return response()->json(['data' => $this->activos->json($this->activos->obtener($activo), true)]);
    }

    public function update(Request $request, int $activo): JsonResponse
    {
        return response()->json(['data' => $this->activos->json($this->activos->actualizar($activo, $request->validate($this->reglas())), true)]);
    }

    /** Asignar a un mensajero (si pidió impresora de repuesto, su pedido queda atendido). */
    public function asignar(Request $request, int $activo): JsonResponse
    {
        $d = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id'], 'observacion' => ['nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->activos->json($this->activos->asignar($activo, (int) $d['user_id'], $d['observacion'] ?? null, $request->user()), true)]);
    }

    /** Recibir la devolución (o la vuelta de reparación). */
    public function devolver(Request $request, int $activo): JsonResponse
    {
        return response()->json(['data' => $this->activos->json($this->activos->devolver($activo, $request->validate(['observacion' => ['nullable', 'string', 'max:500']])['observacion'] ?? null, $request->user()), true)]);
    }

    public function reparacion(Request $request, int $activo): JsonResponse
    {
        return response()->json(['data' => $this->activos->json($this->activos->reparacion($activo, $request->validate(['observacion' => ['nullable', 'string', 'max:500']])['observacion'] ?? null, $request->user()), true)]);
    }

    /** Registrar pérdida (con observación). */
    public function perdida(Request $request, int $activo): JsonResponse
    {
        return response()->json(['data' => $this->activos->json($this->activos->perdida($activo, $request->validate(['observacion' => ['nullable', 'string', 'max:500']])['observacion'] ?? null, $request->user()), true)]);
    }

    public function baja(Request $request, int $activo): JsonResponse
    {
        return response()->json(['data' => $this->activos->json($this->activos->baja($activo, $request->validate(['observacion' => ['nullable', 'string', 'max:500']])['observacion'] ?? null, $request->user()), true)]);
    }

    /** Indicador del mes (YYYY-MM, default el actual). */
    #[QueryParameter('mes', type: 'string', example: '2026-12')]
    public function indicador(Request $request): JsonResponse
    {
        $d = $request->validate(['mes' => ['nullable', 'date_format:Y-m']]);

        return response()->json(['data' => $this->activos->indicador($d['mes'] ?? now()->format('Y-m'))]);
    }

    /** Pedidos de impresora de repuesto de los mensajeros (con su ubicación). */
    #[QueryParameter('estado', type: 'string', description: 'PENDIENTE (default), ATENDIDA o CANCELADA.')]
    public function solicitudes(Request $request): JsonResponse
    {
        $d = $request->validate(['estado' => ['nullable', Rule::in(['PENDIENTE', 'ATENDIDA', 'CANCELADA'])]]);

        return response()->json(['data' => DB::table('solicitud_impresora')->where('estado', $d['estado'] ?? 'PENDIENTE')->orderBy('id')->get()
            ->map(fn ($s) => $this->activos->solicitudJson($s))->values()]);
    }

    private function reglas(): array
    {
        return ['marca' => ['nullable', 'string', 'max:40'], 'modelo' => ['nullable', 'string', 'max:60'], 'sucursal_id' => ['nullable', 'integer', 'exists:branches,id'],
            'es_repuesto' => ['nullable', 'boolean'], 'costo' => ['nullable', 'numeric', 'min:0'], 'comprado_en' => ['nullable', 'date_format:Y-m-d'], 'notas' => ['nullable', 'string', 'max:1000']];
    }
}
