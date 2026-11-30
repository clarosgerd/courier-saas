<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Despacho;
use App\Models\Manifiesto;
use App\Models\ManifiestoItem;
use App\Models\Pieza;
use App\Support\Log\AlmacenLog;
use App\Support\Log\Despachos;
use App\Support\Log\RedTramos;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * StageLOG · LOG-09 Despachos y manifiestos y LOG-10 Recepción y desconsolidación.
 *
 * Despacho ("Despacho 1001"): transportista, tramo, vehículo o guía del transportista, salida y
 * costo; se le leen contenedores cerrados o piezas sueltas y quedan en un manifiesto por destino
 * final. Emitir (quién recibe y su firma), manifiesto imprimible (PDF) y salida (en tránsito).
 * Bandeja "Para transbordo": manifiestos que llegaron y siguen viaje, con el próximo despacho
 * sugerido por la red de tramos.
 *
 * Recepción por número de despacho: resumen, "Recibir todo" (teórica), "Contar uno a uno" (física,
 * esperado / leído / diferencia) y cerrar (faltantes → excepciones en LOG-02). La desconsolidación
 * de contenedores es `POST /log/contenedores/{id}/desconsolidar`.
 *
 * Horas en hora de La Paz.
 */
#[Group('LOG-09/10 Despachos, manifiestos y recepción', weight: 9)]
class DespachosController extends Controller
{
    public function __construct(private Despachos $despachos, private AlmacenLog $almacen) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    #[QueryParameter('tipo', type: "'salientes'|'entrantes'", description: 'Default salientes.')]
    #[QueryParameter('fecha', type: 'string', description: 'Día de salida (Y-m-d). Default hoy; los abiertos y en tránsito salen siempre.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer'], 'tipo' => ['sometimes', Rule::in(['salientes', 'entrantes'])], 'fecha' => ['sometimes', 'date_format:Y-m-d']]);
        $fecha = $f['fecha'] ?? now()->setTimezone(RedTramos::ZONA)->toDateString();
        $col = ($f['tipo'] ?? 'salientes') === 'entrantes' ? 'sucursal_destino_id' : 'sucursal_origen_id';
        $lista = Despacho::with(['transportista:id,nombre', 'sucursalOrigen:id,abreviatura,name', 'sucursalDestino:id,abreviatura,name'])
            ->where($col, $f['sucursal_id'])
            ->where(fn ($q) => $q->whereIn('estado', ['ABIERTO', 'EN_TRANSITO'])->orWhereRaw("(salida_en AT TIME ZONE 'America/La_Paz')::date = ?", [$fecha]))
            ->orderBy('salida_en')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn (Despacho $d) => $this->resumen($d))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            'transportista_id' => ['required', 'integer', Rule::exists('transportista', 'id')->where('activo', true)],
            /** El tramo (define el destino y la llegada estimada). */
            'itinerario_id' => ['nullable', 'integer', 'exists:itinerario,id'],
            /** Sin tramo: el destino. */
            'sucursal_destino_id' => ['required_without:itinerario_id', 'nullable', 'integer', 'exists:branches,id'],
            'vehiculo_id' => ['nullable', 'integer', 'exists:vehiculo,id'],
            'guia_transportista' => ['nullable', 'string', 'max:40'],
            /** Hora de La Paz, `Y-m-d H:i`. */
            'salida_en' => ['required', 'date_format:Y-m-d H:i'],
            'costo' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'descripcion' => ['nullable', 'string', 'max:200'],
        ]);
        $despacho = $this->despachos->crear($d, $request->user());

        return response()->json(['data' => $this->detalle($despacho->fresh())], 201);
    }

    public function show(Request $request, int $despacho): JsonResponse
    {
        return response()->json(['data' => $this->detalle($this->buscar($request, $despacho))]);
    }

    /** Leer un contenedor (cerrado) o una pieza suelta: entra al manifiesto de su destino final. `forzar` saltea el control de la red. */
    public function agregarItem(Request $request, int $despacho): JsonResponse
    {
        $d = $this->buscar($request, $despacho);
        $v = $request->validate(['codigo' => ['required', 'string', 'max:40'], 'forzar' => ['sometimes', 'boolean']]);
        $r = $this->despachos->agregar($d, $v['codigo'], $request->user(), (bool) ($v['forzar'] ?? false));

        return response()->json(['data' => ['agregado' => $r, 'despacho' => $this->detalle($d->fresh())]]);
    }

    public function quitarItem(Request $request, int $despacho, int $item): JsonResponse
    {
        $d = $this->buscar($request, $despacho);
        $this->despachos->quitar($d, ManifiestoItem::with('manifiesto')->findOrFail($item));

        return response()->json(['data' => $this->detalle($d->fresh())]);
    }

    /** Transbordo: agregar un manifiesto que llegó y sigue viaje (sin abrirlo). */
    public function agregarManifiesto(Request $request, int $despacho): JsonResponse
    {
        $d = $this->buscar($request, $despacho);
        $v = $request->validate(['manifiesto_id' => ['required', 'integer']]);
        $this->despachos->agregarManifiesto($d, Manifiesto::findOrFail($v['manifiesto_id']));

        return response()->json(['data' => $this->detalle($d->fresh())]);
    }

    /** Emitir los manifiestos: quién los recibe y su firma (imagen, desde la tablet). */
    public function emitir(Request $request, int $despacho): JsonResponse
    {
        $d = $this->buscar($request, $despacho);
        $v = $request->validate(['entregado_a' => ['nullable', 'string', 'max:150'], 'firma' => ['nullable', 'image', 'max:2048']]);
        $firma = $request->file('firma')?->store('despachos/firmas', 'local');
        $this->despachos->emitir($d, $request->user(), $v['entregado_a'] ?? null, $firma);

        return response()->json(['data' => $this->detalle($d->fresh())]);
    }

    /** Manifiestos del despacho (PDF imprimible, uno por destino final, con firmas). */
    public function pdf(Request $request, int $despacho): Response
    {
        $d = $this->buscar($request, $despacho)->load(['transportista', 'sucursalOrigen', 'sucursalDestino', 'vehiculo']);
        $pdf = Pdf::loadView('pdf.manifiesto', ['d' => $d, 'manifiestos' => $this->manifiestos($d),
            'firmas' => $d->manifiestos()->get()->mapWithKeys(fn (Manifiesto $m) => [$m->id => $m->firma_url && Storage::disk('local')->exists($m->firma_url)
                ? 'data:image/png;base64,'.base64_encode(Storage::disk('local')->get($m->firma_url)) : null])])->setPaper('a4');

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"despacho-{$d->numero}.pdf\""]);
    }

    /** Salida: en tránsito (emite los manifiestos que falten). */
    public function salida(Request $request, int $despacho): JsonResponse
    {
        $d = $this->buscar($request, $despacho);
        $this->despachos->salida($d, $request->user());

        return response()->json(['data' => $this->detalle($d->fresh())]);
    }

    /** Bandeja "Para transbordo": manifiestos que llegaron a esta sucursal y siguen viaje. */
    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    public function transbordo(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer']]);
        $s = (int) $f['sucursal_id'];
        $lista = Manifiesto::with('sucursalDestino:id,abreviatura,name')->where('estado', 'EN_TRANSBORDO')->get()
            ->filter(fn (Manifiesto $m) => $m->despachos()->orderByPivot('orden', 'desc')->first()?->sucursal_destino_id === $s);

        return response()->json(['data' => $lista->map(function (Manifiesto $m) use ($s) {
            $ultimo = $m->despachos()->orderByPivot('orden', 'desc')->first();

            return [
                'id' => $m->id, 'numero' => $m->numero, 'destino' => $m->sucursalDestino?->abreviatura,
                'llego_en_despacho' => $ultimo?->numero, 'piezas' => $this->despachos->piezas($ultimo, $m->id)->count(),
                /** Próximo despacho sugerido por la red de tramos. */
                'sugerencia' => $this->despachos->sugerencia($s, $m->sucursal_destino_id),
            ];
        })->values()]);
    }

    // ---- Recepción ---------------------------------------------------------------------------

    /** Paso 1: resumen del despacho por su número (transportista, origen, manifiestos y lo esperado). */
    public function recepcion(Request $request, int $numero): JsonResponse
    {
        $d = $this->porNumero($request, $numero);

        return response()->json(['data' => $this->detalle($d) + ['control' => $this->despachos->control($d)]]);
    }

    /** "Recibir todo" (recepción teórica). */
    public function recibirTodo(Request $request, int $numero): JsonResponse
    {
        $d = $this->porNumero($request, $numero);
        $this->despachos->recibirTodo($d, $request->user());
        $d->refresh();

        return response()->json(['data' => $this->detalle($d) + ['control' => $this->despachos->control($d)]]);
    }

    /** Paso 2 "Contar uno a uno": una lectura (OK, SOBRANTE, DUPLICADA, EN_CONTENEDOR o DESCONOCIDA). */
    public function leerRecepcion(Request $request, int $numero): JsonResponse
    {
        $d = $this->porNumero($request, $numero);
        $v = $request->validate(['codigo' => ['required', 'string', 'max:40']]);
        $r = $this->despachos->leerRecepcion($d, $v['codigo'], $request->user());

        return response()->json(['data' => $r + ['control' => $this->despachos->control($d)]]);
    }

    /** Cerrar la recepción física: lo no leído queda faltante; excepciones en LOG-02. */
    public function cerrarRecepcion(Request $request, int $numero): JsonResponse
    {
        $d = $this->porNumero($request, $numero);
        $faltantes = $this->despachos->cerrarRecepcion($d, $request->user());
        $d->refresh();

        return response()->json(['data' => $this->detalle($d) + ['faltantes' => $faltantes, 'control' => $this->despachos->control($d)]]);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function buscar(Request $request, int $id): Despacho
    {
        $d = Despacho::findOrFail($id);
        $this->exigirPermisoEnSucursal($request, 'despacho.gestionar', $d->sucursal_origen_id);

        return $d;
    }

    private function porNumero(Request $request, int $numero): Despacho
    {
        $d = Despacho::where('numero', $numero)->first();
        if (! $d) {
            abort(response()->json(['message' => "No existe el despacho {$numero}.", 'codigo' => 'NO_EXISTE'], 404));
        }
        $this->exigirPermisoEnSucursal($request, 'despacho.gestionar', $d->sucursal_destino_id);

        return $d;
    }

    private function resumen(Despacho $d): array
    {
        $piezas = $this->despachos->piezas($d);

        return [
            'id' => $d->id, 'numero' => $d->numero, 'estado' => $d->estado,
            'transportista' => $d->transportista?->nombre,
            'origen' => $d->sucursalOrigen?->abreviatura, 'destino' => $d->sucursalDestino?->abreviatura,
            'salida_en' => substr((string) $d->getRawOriginal('salida_en'), 0, 16),
            'contenedores' => $this->despachos->items($d)->whereNotNull('contenedor_id')->where('estado', '<>', 'SOBRANTE')->count(),
            'piezas' => $piezas->count(), 'peso_kg' => round((float) $piezas->sum('peso_kg'), 2),
            /** Interlínea: la AWB que emitió la aerolínea al dar salida (null si el transportista no es interlínea). */
            'interlinea_awb' => $d->interlinea_awb,
        ];
    }

    private function detalle(Despacho $d): array
    {
        $d->loadMissing(['transportista:id,nombre', 'sucursalOrigen:id,abreviatura,name', 'sucursalDestino:id,abreviatura,name', 'itinerario', 'vehiculo']);
        $manifiestos = $this->manifiestos($d);

        return [
            ...$this->resumen($d),
            'itinerario_id' => $d->itinerario_id,
            'vehiculo' => $d->vehiculo?->placa ?? null,
            'guia_transportista' => $d->guia_transportista,
            'llegada_estimada' => $d->llegada_estimada ? substr((string) $d->getRawOriginal('llegada_estimada'), 0, 16) : null,
            'costo' => (float) $d->costo,
            'recepcion_teorica_en' => $d->recepcion_teorica_en ? substr((string) $d->getRawOriginal('recepcion_teorica_en'), 0, 16) : null,
            'recepcion_fisica_en' => $d->recepcion_fisica_en ? substr((string) $d->getRawOriginal('recepcion_fisica_en'), 0, 16) : null,
            /** Uno por destino final ("LPZ se queda, ORU sigue"). */
            'manifiestos' => $manifiestos,
        ];
    }

    private function manifiestos(Despacho $d): array
    {
        return $d->manifiestos()->with('sucursalDestino:id,abreviatura,name')->orderBy('despacho_manifiesto.orden')->orderBy('manifiesto.id')->get()
            ->map(function (Manifiesto $m) use ($d) {
                $items = $m->items()->with(['contenedor', 'pieza.guia:id,numero,sucursal_destino_id'])->orderBy('id')->get();
                $piezas = $this->despachos->piezas($d, $m->id);

                return [
                    'id' => $m->id, 'numero' => $m->numero, 'estado' => $m->estado,
                    'destino' => $m->sucursalDestino ? ['id' => $m->sucursalDestino->id, 'abreviatura' => $m->sucursalDestino->abreviatura, 'nombre' => $m->sucursalDestino->name] : null,
                    /** Viene de otro despacho (transbordo). */
                    'transbordo' => (int) $m->pivot->orden > 1,
                    'se_queda' => $m->sucursal_destino_id === $d->sucursal_destino_id,
                    'entregado_a' => $m->entregado_a, 'firmado' => (bool) $m->firma_url,
                    'emitido_en' => $m->emitido_en ? substr((string) $m->getRawOriginal('emitido_en'), 0, 16) : null,
                    'contenedores' => $items->whereNotNull('contenedor_id')->map(fn (ManifiestoItem $i) => [
                        'item_id' => $i->id, 'codigo' => $i->contenedor->codigo, 'tipo' => $i->contenedor->tipo, 'estado' => $i->estado,
                        'piezas' => Pieza::where('contenedor_id', $i->contenedor_id)->count(), 'precinto' => $i->contenedor->precinto,
                        'peso_kg' => $i->contenedor->peso_kg !== null ? (float) $i->contenedor->peso_kg : null,
                    ])->values()->all(),
                    'piezas_sueltas' => $items->whereNotNull('pieza_id')->map(fn (ManifiestoItem $i) => [
                        'item_id' => $i->id, 'codigo' => $i->pieza->codigo, 'guia' => $i->pieza->guia?->numero, 'estado' => $i->estado,
                        'peso_kg' => $i->pieza->peso_kg !== null ? (float) $i->pieza->peso_kg : null,
                    ])->values()->all(),
                    'total_piezas' => $piezas->count(), 'peso_kg' => round((float) $piezas->sum('peso_kg'), 2),
                ];
            })->values()->all();
    }
}
