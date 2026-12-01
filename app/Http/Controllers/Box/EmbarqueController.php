<?php

namespace App\Http\Controllers\Box;

use App\Http\Controllers\Controller;
use App\Models\BoxEmbarque;
use App\Models\BoxPaquete;
use App\Models\Branch;
use App\Support\Air\VuelosAereos;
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
 * Lista (modalidad, documento de transporte, paquetes, kg, valor declarado, despachante, estado,
 * fechas) y detalle con la línea de tiempo (Abierto → Cerrado → Salió de Miami → Llegó a aduana →
 * Liberado → Recibido), los documentos de aduana (guía aérea o BL, facturas de compra "42 de 42",
 * DUI, manifiesto; faltantes en PENDIENTE), los avisos de categorías que la modalidad no admite y
 * los paquetes. Se arma leyendo los stickers; "Avanzar" pasa al siguiente estado (evento en cada
 * paquete y aviso al cliente); se anula mientras no salió.
 */
#[Group('BOX-03 Embarques', weight: 3)]
class EmbarqueController extends Controller
{
    public function __construct(private Embarques $embarques) {}

    #[QueryParameter('sucursal_id', type: 'int', description: 'Warehouse de origen o sucursal de destino.')]
    #[QueryParameter('estado', type: 'string', description: 'ABIERTO, CERRADO, EN_TRANSITO, EN_ADUANA, LIBERADO, RECIBIDO o ANULADO. Sin estado: los activos.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['nullable', 'integer'], 'estado' => ['nullable', Rule::in([...array_keys(Embarques::PASOS), 'ANULADO'])]]);
        $lista = BoxEmbarque::query()
            ->when($f['sucursal_id'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('sucursal_origen_id', $s)->orWhere('sucursal_destino_id', $s)))
            ->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e), fn ($q) => $q->whereNotIn('estado', ['RECIBIDO', 'ANULADO']))
            ->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $lista->map(fn ($e) => $this->embarques->json($e))]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            /** Sucursal en Bolivia donde llega y pasa aduana. */
            'destino_id' => ['required', 'integer', 'exists:branches,id'],
            'modalidad' => ['required', Rule::in(array_keys(Embarques::MODALIDADES))],
            ...$this->datos(),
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
        $d = $request->validate([...$this->datos(), 'dui_numero' => ['sometimes', 'nullable', 'string', 'max:40']]);
        if (array_key_exists('llegada_estimada', $d)) {
            $d['llegada_estimada'] = VuelosAereos::aUtc($d['llegada_estimada']);
        }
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

    /** Subir un documento de aduana del embarque (multipart): guía aérea, BL, DUI, manifiesto, permiso u otro. */
    public function documento(Request $request, BoxEmbarque $embarque): JsonResponse
    {
        $d = $request->validate(['tipo' => ['required', Rule::in(['GUIA_AEREA', 'BL', 'DUI', 'MANIFIESTO', 'PERMISO', 'OTRO'])], ...$this->reglasArchivo()]);
        $this->embarques->documento($embarque, $d, $request->file('archivo'), $request->user());

        return response()->json(['data' => $this->embarques->json($embarque->refresh(), true)], 201);
    }

    /** Documento de un paquete (multipart): la factura de compra si no vino con la prealerta, o un permiso. */
    public function documentoPaquete(Request $request, BoxPaquete $paquete): JsonResponse
    {
        $d = $request->validate(['tipo' => ['required', Rule::in(['FACTURA_COMPRA', 'PERMISO', 'OTRO'])], ...$this->reglasArchivo()]);
        $this->embarques->documentoPaquete($paquete, $d, $request->file('archivo'), $request->user());

        return response()->json(['data' => ['paquete' => $paquete->codigo, 'tipo' => $d['tipo']]], 201);
    }

    /** Anular (solo abierto o cerrado): los paquetes quedan libres en el warehouse. */
    public function anular(BoxEmbarque $embarque): JsonResponse
    {
        return response()->json(['data' => $this->embarques->json($this->embarques->anular($embarque), true)]);
    }

    private function datos(): array
    {
        return [
            /** Guía aérea, BL o vuelo y pasajero (equipaje). */
            'documento_transporte' => ['sometimes', 'nullable', 'string', 'max:60'],
            'transportista' => ['sometimes', 'nullable', 'string', 'max:120'],
            'agencia_despachante' => ['sometimes', 'nullable', 'string', 'max:150'],
            'costo_flete_usd' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'llegada_estimada' => ['sometimes', 'nullable', 'date'],
        ];
    }

    private function reglasArchivo(): array
    {
        return ['archivo' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'], 'numero' => ['nullable', 'string', 'max:60'], 'nombre' => ['nullable', 'string', 'max:150']];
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
