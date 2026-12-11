<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Models\CobroQr;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Tarea;
use App\Support\Envios\ReglasTransporte;
use App\Support\Mensajero\EtiquetasZpl;
use App\Support\Mensajero\RecojosMensajero;
use App\Support\Pagos\CobrosQr;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageMESSENGER · MSG-12 Recojo con validación, MSG-13 Recojo sin pre-guía y MSG-14 Impresión de etiquetas.
 *
 * En el recojo, por cada pre-guía: leer las piezas y registrar peso y medidas reales (`medidas`; si
 * cambia el importe, 409 `REQUIERE_ACEPTACION` con antes y ahora → repetir con `cliente_acepta` y la
 * `firma`), cobrar si es al contado, y al final "Recojo completado" (asegurado: 2 fotos y precinto).
 * Un envío que el cliente no cargó: `POST .../recojo/guias` (numeración del celular). Etiquetas: ZPL para
 * la impresora Bluetooth (`GET /mensajero/guias/{guia}/etiqueta`) o el PDF (`/shipments/{guia}/label`).
 */
#[Group('MSG-12/14 Recojos y etiquetas', weight: 12)]
class RecojoController extends Controller
{
    public function __construct(private RecojosMensajero $recojos) {}

    /** Peso y medidas reales de cada pieza de una pre-guía (multipart si va la `firma`). */
    public function medidas(Request $request, int $tarea, string $guia): JsonResponse
    {
        [$t, $g] = [$this->propia($request, $tarea), Guia::findOrFail($guia)];
        $d = $request->validate([
            'piezas' => ['required', 'array', 'min:1'], 'piezas.*.codigo' => ['required', 'string', 'max:40'],
            'piezas.*.peso_kg' => ['required', 'numeric', 'min:0.01', 'max:5000'],
            ...ReglasTransporte::reglas(),
            'piezas.*.largo_cm' => ['nullable', 'numeric', 'min:0'], 'piezas.*.ancho_cm' => ['nullable', 'numeric', 'min:0'], 'piezas.*.alto_cm' => ['nullable', 'numeric', 'min:0'],
            /** "El cliente acepta" el importe nuevo (o su `firma`). */
            'cliente_acepta' => ['sometimes', 'boolean'], 'firma' => ['nullable', 'image', 'max:2048'],
        ]);
        $r = $this->recojos->medir($t, $g, $d['piezas'], $request->boolean('cliente_acepta') || $request->hasFile('firma'), $request->file('firma'));

        return response()->json(['data' => $r + ['por_cobrar' => $this->recojos->porCobrar($g->fresh())]]);
    }

    /** Cobrar al contado en el recojo: efectivo (`recibido` → cambio), QR o cupón. */
    public function cobrar(Request $request, int $tarea, string $guia): JsonResponse
    {
        [$t, $g] = [$this->propia($request, $tarea), Guia::findOrFail($guia)];
        $d = $request->validate(['medio' => ['required', Rule::in(['EFECTIVO', 'QR', 'CUPON'])], 'recibido' => ['required_if:medio,EFECTIVO', 'nullable', 'numeric', 'min:0'],
            /** Código del cupón (medio CUPON): lo que no cubre se cobra después con efectivo o QR. */
            'cupon' => ['required_if:medio,CUPON', 'nullable', 'string', 'max:20']]);
        $r = $this->recojos->cobrar($t, $g, $request->user(), $d['medio'], isset($d['recibido']) ? (float) $d['recibido'] : null, $d['cupon'] ?? null);

        return response()->json(['data' => $r + ['por_cobrar' => $this->recojos->porCobrar($g->fresh())]], 201);
    }

    public function estadoQr(Request $request, int $tarea, string $guia, string $codigo, CobrosQr $cobros): JsonResponse
    {
        [$t, $g] = [$this->propia($request, $tarea), Guia::findOrFail($guia)];
        $this->recojos->exigirDelRecojo($t, $g);
        $c = $cobros->actualizar(CobroQr::where('codigo', $codigo)->where('guia_id', $g->id)->firstOrFail());

        return response()->json(['data' => CobrosQr::json($c) + ['por_cobrar' => $this->recojos->porCobrar($g->fresh())]]);
    }

    /**
     * MSG-13 Recojo sin pre-guía: destinatario, ciudad destino y dirección, servicio, piezas con peso y
     * medidas, modalidad de pago. `numero`: el que le dio el celular sin conexión (de su rango).
     */
    public function nuevaGuia(Request $request, int $tarea): JsonResponse
    {
        $t = $this->propia($request, $tarea);
        $d = $request->validate([
            'destinatario_nombre' => ['required', 'string', 'max:150'], 'destinatario_celular' => ['required', 'string', 'max:20'],
            'ciudad_destino' => ['required', 'string', 'exists:ciudad,nombre'], 'direccion' => ['nullable', 'string', 'max:300'],
            'servicio_id' => ['nullable', 'integer', 'exists:servicio,id'],
            'piezas' => ['required', 'array', 'min:1', 'max:50'], 'piezas.*.peso_kg' => ['required', 'numeric', 'min:0.01'],
            ...ReglasTransporte::reglas(),
            'piezas.*.largo_cm' => ['nullable', 'numeric', 'min:0'], 'piezas.*.ancho_cm' => ['nullable', 'numeric', 'min:0'], 'piezas.*.alto_cm' => ['nullable', 'numeric', 'min:0'],
            'modalidad_pago' => ['required', Rule::in(['PREPAGO', 'COLLECT', 'COD', 'CREDITO'])],
            'monto_cod' => ['required_if:modalidad_pago,COD', 'nullable', 'numeric', 'min:0.01'],
            'numero' => ['nullable', 'integer', 'min:1', 'max:999999999999'],
        ]);
        $g = $this->recojos->nuevaGuia($t, $request->user(), $d, $request->header('X-Dispositivo'));

        return response()->json(['data' => ['id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado, 'importe_total' => (float) $g->importe_total,
            'piezas' => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->pluck('codigo'),
            /** Con el id, para imprimir una sola etiqueta o usar el sticker del kit (MSG-14/22). */
            'piezas_detalle' => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->get(['id', 'codigo', 'nro_pieza'])->map(fn ($p) => ['id' => $p->id, 'codigo' => $p->codigo, 'nro' => (int) $p->nro_pieza])->values(),
            'por_cobrar' => $this->recojos->porCobrar($g)]], 201);
    }

    /**
     * "Recojo completado" (multipart si hay fotos): `guias` = las que el cliente entregó; asegurado:
     * `seguro[{guia_id}][fotos][]` (mín. 2) y `seguro[{guia_id}][precinto]`.
     */
    public function completar(Request $request, int $tarea): JsonResponse
    {
        $t = $this->propia($request, $tarea);
        $d = $request->validate([
            'guias' => ['required', 'array', 'min:1'], 'guias.*' => ['uuid'],
            'seguro' => ['sometimes', 'array'], 'seguro.*.precinto' => ['nullable', 'string', 'max:30'], 'seguro.*.fotos' => ['sometimes', 'array'], 'seguro.*.fotos.*' => ['image', 'max:6144'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'], 'lng' => ['nullable', 'numeric', 'between:-180,180'], 'ocurrido_en' => ['nullable', 'date'],
        ]);
        $seguro = collect($request->input('seguro', []))->map(fn ($x, $id) => ['precinto' => $x['precinto'] ?? null, 'fotos' => $request->file("seguro.{$id}.fotos", [])])->all();
        $punto = isset($d['lat'], $d['lng']) ? [(float) $d['lng'], (float) $d['lat']] : null;
        $this->recojos->completar($t, $request->user(), $d['guias'], $seguro, $punto, $d['ocurrido_en'] ?? null);

        return response()->json(['data' => $this->resultado($t)]);
    }

    /** Recojo fallido: motivo y foto (el cliente lo reprograma). */
    public function fallido(Request $request, int $tarea): JsonResponse
    {
        $t = $this->propia($request, $tarea);
        $d = $request->validate(['motivo' => ['required', 'string', 'max:300'], 'foto' => ['required', 'image', 'max:6144'], 'ocurrido_en' => ['nullable', 'date']]);
        $this->recojos->fallido($t, $request->user(), $d['motivo'], $request->file('foto'), $d['ocurrido_en'] ?? null);

        return response()->json(['data' => $this->resultado($t)]);
    }

    /** MSG-14: ZPL de las etiquetas (todas las piezas o `pieza_id`) para la impresora Bluetooth. */
    #[QueryParameter('pieza_id', type: 'string', description: 'Solo la etiqueta de esa pieza.')]
    public function etiqueta(Request $request, string $guia, EtiquetasZpl $zpl): Response
    {
        $g = Guia::findOrFail($guia);
        $u = $request->user()->id;
        $mia = $g->created_by === $u || Tarea::where('user_id', $u)->where(fn ($q) => $q->where('guia_id', $g->id)
            ->orWhereIn('solicitud_id', DB::table('solicitud_recojo_guia')->where('guia_id', $g->id)->select('solicitud_id')))->exists();
        if (! $mia) {
            abort(response()->json(['message' => 'Esa guía no es de tus tareas.', 'codigo' => 'NO_ES_TUYA'], 404));
        }
        $f = $request->validate(['pieza_id' => ['sometimes', 'uuid']]);
        Pieza::where('guia_id', $g->id)->when($f['pieza_id'] ?? null, fn ($q, $p) => $q->whereKey($p))->update(['etiqueta_impresa' => true]);

        return response($zpl->generar($g, $f['pieza_id'] ?? null), 200, ['Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => "inline; filename=\"guia-{$g->numero}.zpl\""]);
    }

    private function resultado(Tarea $t): array
    {
        $t->refresh();

        return ['tarea_id' => $t->id, 'estado' => $t->estado, 'recojo_estado' => $t->solicitud->fresh()->estado];
    }

    private function propia(Request $request, int $id): Tarea
    {
        $t = Tarea::with('solicitud')->where('user_id', $request->user()->id)->where('tipo', 'RECOJO')->find($id);
        if (! $t) {
            abort(response()->json(['message' => 'Ese recojo no es tuyo.', 'codigo' => 'NO_ES_TUYA'], 404));
        }

        return $t;
    }
}
