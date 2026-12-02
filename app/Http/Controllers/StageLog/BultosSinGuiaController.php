<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Support\Log\BultosSinGuia;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * StageLOG · LOG-21 Bultos sin guía: "sin guía en el sistema, no viaja".
 *
 * Registro (desde LOG-10 o LOG-19, al leer un bulto sin código del sistema): sucursal de origen,
 * foto, datos escritos en el paquete y descripción → etiqueta provisional (SG-000001) y el bulto va a
 * la zona de retenidos. Bandeja con código, origen, recibido en, días retenido (rojo desde 2) y foto;
 * la sucursal de origen ve sus bultos retenidos y los regulariza con la guía que registró (MSG-20 o
 * ADM-20): al vincularla, el bulto se libera.
 */
#[Group('LOG-21 Bultos sin guía', weight: 21)]
class BultosSinGuiaController extends Controller
{
    public function __construct(private BultosSinGuia $bultos) {}

    #[QueryParameter('sucursal_origen_id', type: 'int', description: 'La sucursal de origen ve sus bultos retenidos.')]
    #[QueryParameter('sucursal_recepcion_id', type: 'int')]
    #[QueryParameter('estado', type: 'string', description: 'RETENIDO (default), REGISTRADO o DEVUELTO.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_origen_id' => ['nullable', 'integer'], 'sucursal_recepcion_id' => ['nullable', 'integer'],
            'estado' => ['nullable', Rule::in(['RETENIDO', 'REGISTRADO', 'DEVUELTO'])]]);
        $lista = $this->bultos->bandeja($f['sucursal_origen_id'] ?? null, $f['sucursal_recepcion_id'] ?? null, $f['estado'] ?? 'RETENIDO');

        return response()->json(['data' => $lista, 'meta' => ['total' => $lista->count(), 'en_rojo' => $lista->where('alerta', true)->count()]]);
    }

    /** "Bulto sin guía" (multipart: `foto` obligatoria). Devuelve el código provisional y su etiqueta. */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_recepcion_id' => ['required', 'integer', 'exists:branches,id'],
            'sucursal_origen_id' => ['required', 'integer', 'exists:branches,id'],
            /** Número del despacho en que llegó (LOG-10), si se sabe. */
            'despacho' => ['nullable', 'integer'],
            'datos_visibles' => ['nullable', 'string', 'max:500'],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'foto' => ['required', 'image', 'max:8192'],
        ]);
        $this->exigirPermisoEnSucursal($request, 'bultos_sin_guia.gestionar', (int) $d['sucursal_recepcion_id']);
        $b = $this->bultos->registrar($d, $request->file('foto'), $request->user());

        return response()->json(['data' => $this->bultos->json($b)], 201);
    }

    public function show(int $bulto): JsonResponse
    {
        return response()->json(['data' => $this->bultos->json($this->bultos->obtener($bulto))]);
    }

    public function foto(int $bulto)
    {
        return $this->bultos->foto($this->bultos->obtener($bulto));
    }

    /** Etiqueta provisional (PDF 10 × 10). */
    public function etiqueta(int $bulto): Response
    {
        return $this->bultos->etiqueta($this->bultos->obtener($bulto));
    }

    /** Regularizar con la guía registrada por la sucursal de origen (número o id): el bulto se libera. */
    public function regularizar(Request $request, int $bulto): JsonResponse
    {
        $d = $request->validate(['guia' => ['required', 'string', 'max:40']]);

        return response()->json(['data' => $this->bultos->json($this->bultos->regularizar($this->bultos->obtener($bulto), $d['guia'], $request->user()))]);
    }

    /** Devuelto a origen sin regularizar (con motivo). */
    public function devolver(Request $request, int $bulto): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:300']]);

        return response()->json(['data' => $this->bultos->json($this->bultos->devolver($this->bultos->obtener($bulto), $d['motivo'], $request->user()))]);
    }
}
