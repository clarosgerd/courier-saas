<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Models\Pieza;
use App\Models\Tarea;
use App\Support\Etiquetas\Activos;
use App\Support\Etiquetas\EtiquetasManuales;
use App\Support\Etiquetas\Stickers;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageMESSENGER · MSG-22 Sin impresora: seguir trabajando sin escribir números a mano salvo como
 * último recurso.
 *
 * Motivo (impresora perdida, dañada, sin papel, sin batería): si es pérdida o daño se registra en la
 * impresora asignada; "Solicitar impresora de repuesto" le llega al supervisor con la ubicación.
 * Opción 1 "Usar sticker de mi kit": se pega un sticker del rollo asignado y se escanea (queda
 * vinculado a la pieza). Opción 2 "No tengo el kit": se escribe el número en la caja y se saca una
 * foto; la pieza queda con "Número a mano" hasta que la oficina le pega su sticker (LOG-22).
 */
#[Group('MSG-22 Sin impresora', weight: 22)]
class SinImpresoraController extends Controller
{
    public function __construct(private Stickers $stickers, private EtiquetasManuales $manuales, private Activos $activos) {}

    /** Mis rollos (con lo que queda), la impresora que tengo asignada y mi pedido de repuesto. */
    public function show(Request $request): JsonResponse
    {
        $u = $request->user();
        $impresora = DB::table('activo')->where('tipo', 'IMPRESORA')->where('estado', 'ASIGNADO')->where('user_id', $u->id)->first();
        $pedido = DB::table('solicitud_impresora')->where('user_id', $u->id)->where('estado', 'PENDIENTE')->first();

        return response()->json(['data' => [
            'rollos' => $this->stickers->rollosDe($u),
            'impresora' => $impresora ? $this->activos->json($impresora) : null,
            'pedido_repuesto' => $pedido ? $this->activos->solicitudJson($pedido) : null,
            'motivos' => collect(EtiquetasManuales::MOTIVOS)->except('SIN_KIT')->map(fn ($n, $c) => ['codigo' => $c, 'nombre' => $n])->values(),
        ]]);
    }

    /** Reportar el problema (y, si se pide, solicitar impresora de repuesto con la ubicación). */
    public function reportar(Request $request): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', Rule::in(['PERDIDA', 'DANADA', 'SIN_PAPEL', 'SIN_BATERIA'])], 'solicitar_repuesto' => ['nullable', 'boolean'],
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'], 'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat']]);

        return response()->json(['data' => $this->activos->reportarImpresora($request->user(), $d['motivo'], (bool) ($d['solicitar_repuesto'] ?? false),
            isset($d['lat']) ? (float) $d['lat'] : null, isset($d['lng']) ? (float) $d['lng'] : null)], 201);
    }

    /** Opción 1: el sticker del kit leído para esta pieza. */
    public function sticker(Request $request, string $pieza): JsonResponse
    {
        $p = $this->piezaMia($request, $pieza);
        $d = $request->validate(['codigo' => ['required', 'string', 'max:30']]);
        $codigo = $this->stickers->usar($d['codigo'], $p, $request->user());
        $p->refresh();

        return response()->json(['data' => [
            'sticker' => $codigo, 'pieza' => $p->codigo, 'nro_pieza' => (int) $p->nro_pieza, 'total_piezas' => (int) $p->guia->total_piezas,
            'mensaje' => "Sticker {$codigo} vinculado a la pieza {$p->nro_pieza}/{$p->guia->total_piezas}",
            /** La siguiente pieza de la guía sin sticker del kit (null si era la última). */
            'siguiente' => Pieza::where('guia_id', $p->guia_id)->where('nro_pieza', '>', $p->nro_pieza)->where('etiqueta_estado', '<>', 'PRENUMERADA')
                ->orderBy('nro_pieza')->first(['id', 'codigo', 'nro_pieza']),
        ]], 201);
    }

    /** Opción 2: el número que hay que escribir en la caja (antes de la foto). */
    public function numero(Request $request, string $pieza): JsonResponse
    {
        $p = $this->piezaMia($request, $pieza);

        return response()->json(['data' => ['texto' => EtiquetasManuales::texto($p), 'pieza' => $p->codigo,
            'instruccion' => 'Escríbelo con marcador en dos caras de la caja (en el sobre, en el frente).']]);
    }

    /** Opción 2: la foto del paquete con el número escrito (obligatoria). */
    public function manual(Request $request, string $pieza): JsonResponse
    {
        $p = $this->piezaMia($request, $pieza);
        $d = $request->validate(['foto' => ['required', 'image', 'max:8192'], 'motivo' => ['required', Rule::in(array_keys(EtiquetasManuales::MOTIVOS))]]);
        $em = $this->manuales->registrar($p, $request->user(), $request->file('foto'), $d['motivo']);

        return response()->json(['data' => ['id' => $em->id, 'texto' => $em->texto_escrito, 'pieza' => $p->codigo, 'etiqueta' => 'MANUAL']], 201);
    }

    /** Solo piezas de guías de sus tareas (recojo o entrega). */
    private function piezaMia(Request $request, string $id): Pieza
    {
        $p = Pieza::with('guia')->whereKey($id)->first();
        $mia = $p && Tarea::where('user_id', $request->user()->id)->where(fn ($q) => $q->where('guia_id', $p->guia_id)
            ->orWhereIn('solicitud_id', DB::table('solicitud_recojo_guia')->where('guia_id', $p->guia_id)->select('solicitud_id')))->exists();
        if (! $mia) {
            abort(response()->json(['message' => 'Esa pieza no es de tus tareas.', 'codigo' => 'NO_ES_TUYA'], 404));
        }

        return $p;
    }
}
