<?php

namespace App\Http\Controllers\StageLog;

use App\Actions\Mostrador\EntregarEnVentanillaAction;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Guia;
use App\Support\Calendario\Calendario;
use App\Support\Log\DevolucionesCustodia;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageLOG · LOG-14 Devoluciones y custodia (F2).
 *
 * Pestaña "En devolución": por devolver (intentos agotados o rechazo) con "Iniciar devolución", y las
 * que ya vuelven con el estado de su guía de retorno. Pestaña "En custodia": días en custodia,
 * vencimiento, cargo acumulado y acción al vencer; acciones: pasar a custodia, extender plazo,
 * registrar retiro en sucursal (la entrega en ventanilla) y, ya vencida, destruir o rematar.
 */
#[Group('LOG-14 Devoluciones y custodia', weight: 14)]
class DevolucionesController extends Controller
{
    public function __construct(private DevolucionesCustodia $dc) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer']]);
        $s = (int) $f['sucursal_id'];

        return response()->json(['data' => [
            'en_devolucion' => [
                'por_devolver' => $this->dc->porDevolver($s)->map(fn (Guia $g) => [
                    'id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado, 'intentos' => (int) $g->intentos_entrega,
                    'destinatario' => $g->destinatario['nombre'] ?? null, 'remitente' => $g->remitente['nombre'] ?? null, 'origen' => $g->sucursalOrigen?->abreviatura,
                    'motivo' => DB::table('intento_entrega as i')->join('motivo_no_entrega as m', 'm.id', '=', 'i.motivo_id')->where('i.guia_id', $g->id)
                        ->orderByDesc('i.ocurrido_en')->value('m.descripcion'),
                ])->values(),
                'en_curso' => $this->dc->enDevolucion($s)->map(fn ($par) => [
                    'id' => $par[0]->id, 'numero' => $par[0]->numero, 'remitente' => $par[0]->remitente['nombre'] ?? null,
                    /** La guía de retorno y su estado. */
                    'retorno' => $par[1] ? ['id' => $par[1]->id, 'numero' => $par[1]->numero, 'estado' => $par[1]->estado,
                        'estado_nombre' => DB::table('estado_tracking')->where('codigo', $par[1]->estado)->value('nombre_interno')] : null,
                ])->values(),
            ],
            'en_custodia' => $this->dc->custodias($s)->map(fn ($c) => [
                'id' => $c->id, 'guia_id' => $c->guia_id, 'numero' => $c->numero, 'destinatario' => json_decode($c->destinatario, true)['nombre'] ?? null,
                'piezas' => (int) $c->total_piezas, 'motivo' => $c->motivo, 'desde' => substr(Calendario::local($c->inicio), 0, 10), 'prorrogas' => (int) $c->prorrogas,
                'accion_al_vencer' => $c->accion_al_vencer,
            ] + DevolucionesCustodia::calculo($c))->values(),
        ]]);
    }

    /** Pasar a custodia (por número de guía): se retira en esta sucursal y vence en `operacion.dias_custodia` días. */
    public function custodia(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'], 'numero' => ['required', 'integer'],
            'motivo' => ['sometimes', Rule::in(['NO_RECLAMADO', 'RETIRO_SUCURSAL', 'RETENIDO', 'RECHAZADO'])],
            'accion_al_vencer' => ['sometimes', Rule::in(['DEVOLVER', 'DESTRUIR', 'REMATAR'])],
        ]);
        $g = Guia::where('numero', $d['numero'])->firstOrFail();
        $id = $this->dc->entrar($g, $d['sucursal_id'], $d['motivo'] ?? 'NO_RECLAMADO', $d['accion_al_vencer'] ?? 'DEVOLVER', $request->user());

        return response()->json(['data' => $this->custodiaJson($id)], 201);
    }

    public function extender(Request $request, int $custodia): JsonResponse
    {
        $c = $this->buscar($request, $custodia);
        $d = $request->validate(['dias' => ['required', 'integer', 'min:1', 'max:180'], 'motivo' => ['required', 'string', 'max:300']]);
        $this->dc->extender($c, $d['dias'], $d['motivo']);

        return response()->json(['data' => $this->custodiaJson($c->id)]);
    }

    /**
     * Registrar el retiro en sucursal: la entrega en ventanilla (lee todas las piezas, quién retira y el
     * cobro). Se cobra el almacenaje acumulado (pago ALMACENAJE, facturado junto con el envío por cobrar)
     * más lo que hubiera por cobrar o contra entrega: sin `cobro.medio`, 422 con el total. Ver
     * `docs/stagelog-devoluciones-custodia.md`.
     */
    public function retiro(Request $request, int $custodia, EntregarEnVentanillaAction $ventanilla): JsonResponse
    {
        $c = $this->buscar($request, $custodia);
        $d = $request->validate([
            'receptor_nombre' => ['required', 'string', 'max:150'], 'receptor_doc' => ['required', 'string', 'max:20'], 'receptor_parentesco' => ['nullable', 'string', 'max:40'],
            'piezas' => ['required', 'array', 'min:1'], 'piezas.*' => ['string', 'max:40'],
            'cobro' => ['nullable', 'array'], 'cobro.medio' => ['nullable', Rule::in(['EFECTIVO', 'QR'])], 'cobro.recibido' => ['nullable', 'numeric', 'min:0'],
            'cobro.referencia' => ['nullable', 'string', 'max:100'], 'observaciones' => ['nullable', 'string', 'max:300'],
        ]);
        $g = Guia::with('piezas')->findOrFail($c->guia_id);
        $r = $ventanilla->entregar($g, $d, Branch::findOrFail($c->sucursal_id), $request->user());

        return response()->json(['data' => ['guia' => $g->numero, 'estado' => $r['guia']->estado, 'cambio' => $r['cambio']] + $this->custodiaJson($c->id)]);
    }

    /** Ya vencida, con acción DESTRUIR o REMATAR: confirmarlo (la guía se anula con el motivo). */
    public function cerrar(Request $request, int $custodia): JsonResponse
    {
        $c = $this->buscar($request, $custodia);
        $d = $request->validate(['accion' => ['required', Rule::in(['DESTRUIR', 'REMATAR'])], 'observaciones' => ['nullable', 'string', 'max:300']]);
        if (! DevolucionesCustodia::calculo($c)['vencida']) {
            abort(response()->json(['message' => 'La custodia todavía no venció.', 'errors' => ['accion' => ['La custodia todavía no venció.']]], 422));
        }
        $this->dc->cerrar($c, $d['accion'], $request->user(), $d['observaciones'] ?? null);

        return response()->json(['data' => $this->custodiaJson($c->id)]);
    }

    /** "Iniciar devolución" de una guía de la sucursal (intentos agotados, rechazada o en custodia). */
    public function iniciar(Request $request, string $guia): JsonResponse
    {
        $g = Guia::findOrFail($guia);
        $this->exigirPermisoEnSucursal($request, 'devolucion.gestionar', $g->sucursal_destino_id);
        $d = $request->validate(['motivo' => ['required', 'string', 'max:200']]);
        $r = $this->dc->iniciarDevolucion($g, $request->user(), $d['motivo']);

        return response()->json(['data' => ['original' => ['numero' => $g->numero, 'estado' => $g->fresh()->estado],
            'retorno' => ['id' => $r->id, 'numero' => $r->numero, 'estado' => $r->estado, 'para' => $r->destinatario['nombre'] ?? null]]], 201);
    }

    private function buscar(Request $request, int $id): object
    {
        $c = DB::table('custodia')->find($id);
        abort_if(! $c, 404);
        $this->exigirPermisoEnSucursal($request, 'devolucion.gestionar', $c->sucursal_id);

        return $c;
    }

    private function custodiaJson(int $id): array
    {
        $c = DB::table('custodia')->join('guia', 'guia.id', '=', 'custodia.guia_id')->where('custodia.id', $id)->first(['custodia.*', 'guia.numero', 'guia.estado as guia_estado']);

        return ['custodia' => [
            'id' => $c->id, 'numero' => $c->numero, 'estado' => $c->estado, 'guia_estado' => $c->guia_estado, 'motivo' => $c->motivo,
            'accion_al_vencer' => $c->accion_al_vencer, 'prorrogas' => (int) $c->prorrogas, 'observaciones' => $c->observaciones,
            'cargo' => $c->cargo_cobrado !== null ? (float) $c->cargo_cobrado : null,
        ] + DevolucionesCustodia::calculo($c)];
    }
}
