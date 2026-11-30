<?php

namespace App\Http\Controllers\Box;

use App\Http\Controllers\Controller;
use App\Models\BoxEmbarque;
use App\Models\BoxPaquete;
use App\Models\Branch;
use App\Support\Box\Embarques;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * StageBOX · Embarques internacionales.
 *
 * Lista (modalidad, paquetes, kg, estado, documentos pendientes) y detalle con la línea de tiempo
 * (Abierto → Salió de Miami → En aduana → Liberado → Recibido), los documentos (guía del
 * transporte, facturas de compra "42 de 42", DUI, manifiesto) y los paquetes. Se arma leyendo los
 * stickers; "Avanzar" pasa al siguiente estado (evento en cada paquete y aviso al cliente).
 */
#[Group('BOX-03 Embarques', weight: 3)]
class EmbarqueController extends Controller
{
    public function __construct(private Embarques $embarques) {}

    #[QueryParameter('sucursal_id', type: 'int', description: 'Warehouse de origen o sucursal de destino.')]
    #[QueryParameter('estado', type: 'string', description: 'ABIERTO, SALIO, EN_ADUANA, LIBERADO o RECIBIDO. Sin estado: los no recibidos.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['nullable', 'integer'], 'estado' => ['nullable', Rule::in(array_keys(Embarques::PASOS))]]);
        $lista = BoxEmbarque::query()
            ->when($f['sucursal_id'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('sucursal_origen_id', $s)->orWhere('sucursal_destino_id', $s)))
            ->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e), fn ($q) => $q->where('estado', '<>', 'RECIBIDO'))
            ->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $lista->map(fn ($e) => $this->embarques->json($e))]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            /** Sucursal en Bolivia donde llega y pasa aduana. */
            'destino_id' => ['required', 'integer', 'exists:branches,id'],
            'modalidad' => ['required', Rule::in(['AEREO', 'MARITIMO', 'EQUIPAJE'])],
            'agencia_despachante' => ['nullable', 'string', 'max:150'],
            'guia_transporte' => ['nullable', 'string', 'max:60'],
        ]);
        $this->exigirPermisoEnSucursal($request, 'box.embarcar', $d['sucursal_id']);

        return response()->json(['data' => $this->embarques->json($this->embarques->crear(Branch::findOrFail($d['sucursal_id']), $d, $request->user()), true)], 201);
    }

    public function show(BoxEmbarque $embarque): JsonResponse
    {
        return response()->json(['data' => $this->embarques->json($embarque, true)]);
    }

    public function update(Request $request, BoxEmbarque $embarque): JsonResponse
    {
        $d = $request->validate(['agencia_despachante' => ['sometimes', 'nullable', 'string', 'max:150'], 'guia_transporte' => ['sometimes', 'nullable', 'string', 'max:60']]);
        $embarque->update($d);

        return response()->json(['data' => $this->embarques->json($embarque->refresh(), true)]);
    }

    /** Leer el sticker de un paquete (UBB-B…). */
    public function agregar(Request $request, BoxEmbarque $embarque): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:60']]);
        $this->embarques->agregar($embarque, $d['codigo']);

        return response()->json(['data' => $this->embarques->json($embarque, true)]);
    }

    public function quitar(BoxEmbarque $embarque, BoxPaquete $paquete): JsonResponse
    {
        $this->embarques->quitar($embarque, $paquete);

        return response()->json(['data' => $this->embarques->json($embarque, true)]);
    }

    /** Subir un documento (multipart): guía del transporte, DUI u otro. */
    public function documento(Request $request, BoxEmbarque $embarque): JsonResponse
    {
        $d = $request->validate(['tipo' => ['required', Rule::in(['GUIA_TRANSPORTE', 'DUI', 'OTRO'])], 'archivo' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'nombre' => ['nullable', 'string', 'max:150']]);
        $this->embarques->documento($embarque, $d['tipo'], $request->file('archivo'), $d['nombre'] ?? null, $request->user());

        return response()->json(['data' => $this->embarques->json($embarque, true)], 201);
    }

    /** "Avanzar" al siguiente estado. */
    public function avanzar(Request $request, BoxEmbarque $embarque): JsonResponse
    {
        return response()->json(['data' => $this->embarques->json($this->embarques->avanzar($embarque, $request->user()), true)]);
    }

    /** Manifiesto del embarque (PDF A4). */
    public function manifiesto(BoxEmbarque $embarque): Response
    {
        $pdf = Pdf::loadView('pdf.box-manifiesto', ['e' => $this->embarques->json($embarque, true), 'empresa' => tenant('name') ?? config('app.name')])->setPaper('a4');

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="manifiesto-'.$embarque->codigo.'.pdf"']);
    }
}
