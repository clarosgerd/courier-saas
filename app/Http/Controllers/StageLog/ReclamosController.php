<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Reclamo;
use App\Support\Calendario\Calendario;
use App\Support\Log\GuiaInterna;
use App\Support\Reclamos\Reclamos;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * StageLOG · LOG-15 Incidencias y reclamos (F2): el tablero kanban y el detalle para resolver.
 *
 * Columnas Recibido, En revisión, Aprobado, Rechazado y Pagado (las dos últimas, los de los últimos 30
 * días); cada tarjeta con guía, cliente, tipo, monto y días restantes de plazo. Mover una tarjeta es
 * la acción de la bandeja de reclamos: `POST /admin/reclamos/{id}/revisar|aprobar|rechazar|pagar` y
 * los mensajes al cliente (`/mensajes`).
 *
 * Detalle: el reclamo con sus evidencias y mensajes, el tracking interno de la guía y el seguro con sus
 * artículos declarados si iba asegurada.
 */
#[Group('LOG-15 Incidencias y reclamos', weight: 15)]
class ReclamosController extends Controller
{
    private const COLUMNAS = ['RECIBIDO', 'EN_REVISION', 'APROBADO', 'RECHAZADO', 'PAGADO'];

    public function __construct(private Reclamos $reclamos, private GuiaInterna $guias) {}

    #[QueryParameter('sucursal_id', type: 'int', description: 'Solo los de guías que salen o llegan a esa sucursal.')]
    #[QueryParameter('tipo', type: "'PERDIDA'|'DANO'|'DEMORA'|'FALTANTE'|'COBRO'")]
    public function tablero(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['sometimes', 'integer'], 'tipo' => ['sometimes', 'string', 'max:10']]);
        $hace30 = now()->subDays(30)->format('Y-m-d H:i:s');
        $lista = Reclamo::with(['guia:id,numero,asegurado,sucursal_origen_id,sucursal_destino_id', 'cliente:id,codigo,nombre'])
            ->when($f['sucursal_id'] ?? null, fn ($q, $s) => $q->whereHas('guia', fn ($g) => $g->where('sucursal_origen_id', $s)->orWhere('sucursal_destino_id', $s)))
            ->when($f['tipo'] ?? null, fn ($q, $t) => $q->where('tipo', $t))
            ->where(fn ($q) => $q->whereIn('estado', ['RECIBIDO', 'EN_REVISION', 'APROBADO'])
                ->orWhere(fn ($w) => $w->whereIn('estado', ['RECHAZADO', 'PAGADO'])->where('created_at', '>=', $hace30)))
            ->orderBy('plazo_respuesta')->orderBy('numero')->limit(500)->get();
        $hoy = Calendario::dia();

        return response()->json(['data' => collect(self::COLUMNAS)->map(fn ($col) => [
            'estado' => $col, 'nombre' => Reclamos::ESTADOS[$col] ?? $col,
            'tarjetas' => $lista->where('estado', $col)->map(fn (Reclamo $r) => [
                'id' => $r->id, 'numero' => $r->numero, 'guia' => $r->guia?->numero, 'cliente' => $r->cliente?->nombre,
                'tipo' => ['codigo' => $r->tipo, 'nombre' => Reclamos::TIPOS[$r->tipo] ?? $r->tipo],
                /** El aprobado si ya lo hay; si no, el reclamado. */
                'monto' => (float) ($r->monto_aprobado ?? $r->monto_reclamado),
                'asegurado' => (bool) $r->guia?->asegurado,
                /** Días hasta el plazo de respuesta (negativo = vencido); solo mientras está abierto. */
                'dias_restantes' => in_array($r->estado, ['RECIBIDO', 'EN_REVISION'], true) && $r->plazo_respuesta ? (int) $hoy->diffInDays($r->plazo_respuesta, false) : null,
            ])->values(),
        ])->values()]);
    }

    /** Detalle: reclamo (evidencias y mensajes), tracking interno de la guía y seguro con sus artículos. */
    public function show(int $reclamo): JsonResponse
    {
        $r = Reclamo::findOrFail($reclamo);
        $detalle = $this->guias->detalle($r->guia);

        return response()->json(['data' => [
            'reclamo' => $this->reclamos->json($r, true),
            /** Fotos y documentos que subió el cliente (descarga: `GET /admin/reclamos/{id}/adjuntos/{documento}`). */
            'evidencias' => DB::table('reclamo_documento')->where('reclamo_id', $r->id)->whereNotNull('url')->where('autor_tipo', 'CLIENTE')
                ->orderBy('id')->get(['id', 'tipo', 'nombre', 'mime'])->map(fn ($d) => (array) $d)->all(),
            'guia' => $detalle['cabecera'] + ['resumen' => $detalle['resumen']],
            'tracking' => $detalle['tracking'],
            'seguro' => $detalle['seguro'],
        ]]);
    }
}
