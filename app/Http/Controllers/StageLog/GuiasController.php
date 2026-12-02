<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\EventoTracking;
use App\Models\Guia;
use App\Models\SolicitudCambioEntrega;
use App\Support\Log\CambiosDestinatario;
use App\Support\Log\GuiaInterna;
use App\Support\Log\ModoSimplificado;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * StageLOG · LOG-12 Búsqueda y detalle interno de guía, y LOG-13 Solicitudes de cambio del destinatario.
 *
 * Búsqueda: un solo campo (guía, pieza, AWB, despacho, manifiesto, celular, carnet, NIT o nombre).
 * Detalle: cabecera con chips y todas las pestañas (resumen, piezas con lecturas, tracking interno con
 * anulados, ruta, seguro, cambios del destinatario, cobros, notificaciones y auditoría). Acciones con
 * permiso: evento manual con motivo, anular un evento, anular la guía. Reimprimir etiquetas:
 * `GET /shipments/{guia}/label`; crear una excepción: `POST /excepciones`.
 */
#[Group('LOG-12/13 Guías y cambios del destinatario', weight: 12)]
class GuiasController extends Controller
{
    public function __construct(private GuiaInterna $guias, private CambiosDestinatario $cambios) {}

    #[QueryParameter('q', type: 'string', required: true)]
    public function buscar(Request $request): JsonResponse
    {
        $d = $request->validate(['q' => ['required', 'string', 'min:1', 'max:80']]);
        $r = $this->guias->buscar($d['q']);

        return response()->json(['data' => [
            /** Qué se encontró: GUIA, PIEZA, AWB, DESPACHO, MANIFIESTO, CONTACTO (celular, carnet o NIT), NOMBRE o NADA. */
            'tipo' => $r['tipo'],
            'referencia' => $r['referencia'],
            'guias' => $r['guias']->map(fn (Guia $g) => $this->guias->fila($g))->values(),
        ]]);
    }

    #[QueryParameter('pieza_id', type: 'string', description: 'Tracking de una sola pieza.')]
    #[QueryParameter('solo_publicos', type: 'bool', description: 'Tracking: "Mostrar solo eventos públicos".')]
    public function show(Request $request, string $guia): JsonResponse
    {
        $g = $this->buscarGuia($request, $guia, 'guia.ver');
        $f = $request->validate(['pieza_id' => ['sometimes', 'uuid'], 'solo_publicos' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $this->guias->detalle($g, $f['pieza_id'] ?? null, $request->boolean('solo_publicos'))]);
    }

    /**
     * Rótulo (modo simplificado): lo que se escribe en el sobre de cada pieza ("LPZ 12346-5 · 1/1").
     * Solo para guías de una sucursal de origen en modo simplificado; las piezas quedan con etiqueta
     * ROTULO (en modo completo se imprime el sticker).
     */
    public function rotulos(Request $request, string $guia): JsonResponse
    {
        $g = $this->buscarGuia($request, $guia, 'guia.ver');

        return response()->json(['data' => ['guia' => $g->numero, 'rotulos' => app(ModoSimplificado::class)->rotular($g),
            'instruccion' => 'Escríbelo con marcador en dos caras de la caja (en el sobre, en el frente).']]);
    }

    /** Un archivo de evidencia de la guía (foto de entrega, firma, documento, fachada, fotos del seguro). */
    #[QueryParameter('path', type: 'string', required: true, description: 'El `path` de `tracking[].archivos`.')]
    public function evidencia(Request $request, string $guia): StreamedResponse
    {
        $g = $this->buscarGuia($request, $guia, 'guia.ver');
        $d = $request->validate(['path' => ['required', 'string', 'max:300']]);
        if (! GuiaInterna::esEvidenciaDe($g, $d['path']) || ! Storage::disk('local')->exists($d['path'])) {
            abort(response()->json(['message' => 'Ese archivo no es de esta guía.', 'codigo' => 'NO_EXISTE'], 404));
        }

        return Storage::disk('local')->response($d['path']);
    }

    /** Registrar un evento manual (con motivo) para la guía o una pieza. */
    public function evento(Request $request, string $guia): JsonResponse
    {
        $g = $this->buscarGuia($request, $guia, 'guia.evento');
        $d = $request->validate([
            'estado' => ['required', 'string', Rule::exists('estado_tracking', 'codigo'), Rule::notIn(['ANU', 'ENT'])],
            'motivo' => ['required', 'string', 'max:500'], 'pieza_id' => ['nullable', 'uuid'], 'sucursal_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);
        $this->guias->eventoManual($g, $request->user(), $d['estado'], $d['motivo'], $d['pieza_id'] ?? null, $d['sucursal_id'] ?? null);

        return response()->json(['data' => $this->guias->detalle($g->fresh())], 201);
    }

    /** Anular un evento (queda en gris tachado con quién lo anuló); la pieza vuelve a su estado anterior. */
    public function anularEvento(Request $request, string $guia, string $evento): JsonResponse
    {
        $g = $this->buscarGuia($request, $guia, 'guia.evento');
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        $this->guias->anularEvento($g, EventoTracking::findOrFail($evento), $request->user(), $d['motivo']);

        return response()->json(['data' => $this->guias->detalle($g->fresh())]);
    }

    public function anular(Request $request, string $guia): JsonResponse
    {
        $g = $this->buscarGuia($request, $guia, 'guia.anular');
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        $this->guias->anularGuia($g, $request->user(), $d['motivo']);

        return response()->json(['data' => $this->guias->detalle($g->fresh())]);
    }

    // ---- LOG-13 ----------------------------------------------------------------------------

    #[QueryParameter('estado', type: "'PENDIENTES'|'APLICADA'|'RECHAZADA'|'VENCIDA'", description: 'Default PENDIENTES (aprobación o pago).')]
    #[QueryParameter('tipo', type: "'FECHA'|'DIRECCION'|'RETIRO_SUCURSAL'|'AUTORIZADO'|'INSTRUCCION'")]
    #[QueryParameter('sucursal_id', type: 'int', description: 'Sucursal de destino de la guía.')]
    public function cambios(Request $request): JsonResponse
    {
        $f = $request->validate([
            'estado' => ['sometimes', Rule::in(['PENDIENTES', 'APLICADA', 'RECHAZADA', 'VENCIDA'])],
            'tipo' => ['sometimes', Rule::in(['FECHA', 'DIRECCION', 'RETIRO_SUCURSAL', 'AUTORIZADO', 'INSTRUCCION'])],
            'sucursal_id' => ['sometimes', 'integer'],
        ]);
        $estado = $f['estado'] ?? 'PENDIENTES';
        $lista = DB::table('solicitud_cambio_entrega as c')->join('guia', 'guia.id', '=', 'c.guia_id')
            ->when($estado === 'PENDIENTES', fn ($q) => $q->whereIn('c.estado', CambiosDestinatario::PENDIENTES), fn ($q) => $q->where('c.estado', $estado))
            ->when($f['tipo'] ?? null, fn ($q, $t) => $q->where('c.tipo', $t))
            ->when($f['sucursal_id'] ?? null, fn ($q, $s) => $q->where('guia.sucursal_destino_id', $s))
            ->orderByDesc('c.solicitado_en')->limit(200)->get(['c.*', 'guia.numero as guia_numero']);

        return response()->json(['data' => $lista->map(fn ($c) => ['guia' => $c->guia_numero] + GuiaInterna::cambioJson($c))->values()]);
    }

    /** Aprobar una pendiente (en nombre del remitente): se aplica a la guía y se avisa al destinatario. */
    public function aprobarCambio(Request $request, int $cambio): JsonResponse
    {
        $c = $this->cambio($request, $cambio);
        $this->cambios->aprobar($c, $request->user());

        return response()->json(['data' => $this->cambioJson($c)]);
    }

    public function rechazarCambio(Request $request, int $cambio): JsonResponse
    {
        $c = $this->cambio($request, $cambio);
        $d = $request->validate(['motivo' => ['required', 'string', 'max:300']]);
        $this->cambios->rechazar($c, $request->user(), $d['motivo']);

        return response()->json(['data' => $this->cambioJson($c)]);
    }

    // ---- interno ----------------------------------------------------------------------------

    /** Por id (UUID) o por número. */
    private function buscarGuia(Request $request, string $guia, string $permiso): Guia
    {
        $g = preg_match('/^[0-9a-f-]{36}$/i', $guia) ? Guia::findOrFail($guia) : Guia::where('numero', (int) $guia)->firstOrFail();
        $this->exigirPermisoSobreGuia($request, $permiso, $g);

        return $g;
    }

    private function cambio(Request $request, int $id): SolicitudCambioEntrega
    {
        $c = SolicitudCambioEntrega::findOrFail($id);
        $this->exigirPermisoSobreGuia($request, 'cambio_destinatario.gestionar', Guia::findOrFail($c->guia_id));

        return $c;
    }

    /** Con el permiso limitado a algunas sucursales: la guía tiene que salir o llegar a una de ellas. */
    private function exigirPermisoSobreGuia(Request $request, string $permiso, Guia $g): void
    {
        $permitidas = $this->sucursalesPermitidas($request, $permiso);
        if ($permitidas !== null && ! array_intersect($permitidas, [$g->sucursal_origen_id, $g->sucursal_destino_id])) {
            $this->exigirPermisoEnSucursal($request, $permiso, $g->sucursal_destino_id);
        }
    }

    private function cambioJson(SolicitudCambioEntrega $c): array
    {
        $fila = DB::table('solicitud_cambio_entrega as c')->join('guia', 'guia.id', '=', 'c.guia_id')->where('c.id', $c->id)->first(['c.*', 'guia.numero as guia_numero']);

        return ['guia' => $fila->guia_numero] + GuiaInterna::cambioJson($fila);
    }
}
