<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Guia;
use App\Support\Log\ImportacionManifiestos;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * StageLOG · LOG-20 Importación de manifiestos: transición para las sucursales que todavía hacen el
 * manifiesto en Excel.
 *
 * Paso 1: sucursal de origen y el archivo (plantilla descargable con las columnas de siempre).
 * Paso 2: una fila por envío con su estado (VALIDA, ERROR) y los errores en lenguaje claro; edición
 * en línea de la celda y "Validar de nuevo". Paso 3: el resumen ("3 guías válidas, 2 con número de
 * talonario") y "Crear guías": quedan en "Recogido" en la sucursal de origen, con sus etiquetas; el
 * despacho se arma en LOG-09 ("Armar manifiestos automáticos"). Historial por sucursal.
 *
 * Origen foto: la hoja escrita a mano o impresa se lee automáticamente; cada fila trae su confianza de
 * lectura y la casilla obligatoria "Revisé esta fila" (sin revisar no se crea la guía), con la imagen al
 * lado de la tabla.
 */
#[Group('LOG-20 Importación de manifiestos', weight: 20)]
class ImportacionesController extends Controller
{
    public function __construct(private ImportacionManifiestos $imp) {}

    /** Historial: importaciones con fecha, filas, guías creadas y quién confirmó. */
    #[QueryParameter('sucursal_id', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['nullable', 'integer']]);

        return response()->json(['data' => $this->imp->historial($f['sucursal_id'] ?? null)]);
    }

    /** Plantilla de Excel (hoja "Manifiesto" y hoja "Códigos"). */
    public function plantilla(): BinaryFileResponse
    {
        return response()->download($this->imp->plantilla(), 'plantilla-manifiesto.xlsx')->deleteFileAfterSend();
    }

    /** Paso 1: subir el Excel (multipart `archivo`) de una sucursal de origen; vuelve validado. */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            'archivo' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:10240']]);
        $this->exigirPermisoEnSucursal($request, 'importacion.manifiestos', (int) $d['sucursal_id']);
        $archivo = $request->file('archivo');
        $ruta = $archivo->store('importaciones', 'local');
        $ext = strtolower($archivo->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx';
        $i = $this->imp->cargar((int) $d['sucursal_id'], Storage::disk('local')->path($ruta), $ext, $ruta, $request->user());

        return response()->json(['data' => $this->imp->json($i)], 201);
    }

    /** Paso 1 con foto (multipart `foto`, JPG o PNG): se lee la hoja y cada fila queda para revisar. */
    public function storeFoto(Request $request): JsonResponse
    {
        $d = $request->validate(['sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            'foto' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192']]);
        $this->exigirPermisoEnSucursal($request, 'importacion.manifiestos', (int) $d['sucursal_id']);
        $foto = $request->file('foto');
        $ruta = $foto->store('importaciones/fotos', 'local');
        $i = $this->imp->cargarFoto((int) $d['sucursal_id'], (string) file_get_contents($foto->getRealPath()), (string) $foto->getMimeType(), $ruta, $request->user());

        return response()->json(['data' => $this->imp->json($i)], 201);
    }

    /** La foto de la hoja (para verla al lado de la tabla). */
    public function foto(Request $request, int $importacion)
    {
        $i = $this->obtener($request, $importacion);
        if ($i->origen !== 'FOTO' || ! Storage::disk('local')->exists($i->archivo_url)) {
            abort(response()->json(['message' => 'Esta importación no tiene foto.', 'codigo' => 'NO_EXISTE'], 404));
        }

        return Storage::disk('local')->response($i->archivo_url);
    }

    /** Las filas con su estado y errores. */
    public function show(Request $request, int $importacion): JsonResponse
    {
        return response()->json(['data' => $this->imp->json($this->obtener($request, $importacion))]);
    }

    /**
     * Edición en línea: las celdas corregidas de una fila (`datos`, claves de la plantilla) y, si vino de
     * una foto, `revisada` ("Revisé esta fila"); vuelve a validar.
     */
    public function corregir(Request $request, int $importacion, int $fila): JsonResponse
    {
        $d = $request->validate(['datos' => ['required_without:revisada', 'array'], 'revisada' => ['sometimes', 'boolean']]);
        $i = $this->obtener($request, $importacion);
        if (isset($d['datos'])) {
            $i = $this->imp->corregir($i, $fila, $d['datos']);
        }
        if (array_key_exists('revisada', $d)) {
            $i = $this->imp->revisar($i, $fila, (bool) $d['revisada'], $request->user());
        }

        return response()->json(['data' => $this->imp->json($i)]);
    }

    /** "Validar de nuevo". */
    public function validar(Request $request, int $importacion): JsonResponse
    {
        return response()->json(['data' => $this->imp->json($this->imp->validar($this->obtener($request, $importacion)))]);
    }

    /** "Crear guías" con las filas válidas: quedan en "Recogido" en la sucursal de origen, con su etiqueta. */
    public function confirmar(Request $request, int $importacion): JsonResponse
    {
        $i = $this->obtener($request, $importacion);
        $guias = $this->imp->confirmar($i, $request->user());

        return response()->json(['data' => $this->imp->json($this->imp->obtener($i->id)) + [
            'creadas' => $guias->map(fn (Guia $g) => ['id' => $g->id, 'numero' => $g->numero, 'canal' => $g->canal,
                'etiqueta_url' => route('tenant.shipments.label', $g)])->values(),
        ]]);
    }

    public function anular(Request $request, int $importacion): JsonResponse
    {
        $i = $this->obtener($request, $importacion);
        $this->imp->anular($i);

        return response()->json(['data' => $this->imp->json($this->imp->obtener($i->id))]);
    }

    private function obtener(Request $request, int $id): object
    {
        $i = $this->imp->obtener($id);
        $this->exigirPermisoEnSucursal($request, 'importacion.manifiestos', (int) $i->sucursal_id);

        return $i;
    }
}
