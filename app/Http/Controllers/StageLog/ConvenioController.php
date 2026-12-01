<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Support\Air\Interlinea;
use App\Support\Box\InteriorBox;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageLOG · LOG-23 Envíos de otras empresas (convenios).
 *
 * Para la courier que entrega al interior. Bandeja de solicitudes de empresas con convenio (por
 * ejemplo, un casillero): empresa de origen, destinatario, ciudad, piezas, peso, hace cuánto.
 * Aceptar crea la guía propia (cliente = la empresa de origen como cliente corporativo, a crédito
 * según el convenio, o por cobrar al destinatario) e imprime su sticker; la empresa de origen ve
 * "Aceptado" y su cliente "En camino a su ciudad". Rechazar pide motivo (fuera de cobertura,
 * contenido no permitido). Pestaña Convenios: empresas con convenio, ciudades atendidas, servicio,
 * tarifa y crédito. Solo se ve lo que la otra empresa comparte para cada envío.
 */
#[Group('LOG-23 Envíos de otras empresas', weight: 23)]
class ConvenioController extends Controller
{
    public function __construct(private Interlinea $convenios, private InteriorBox $interior) {}

    #[QueryParameter('estado', type: 'string', description: 'SOLICITADO, APROBADO, RECHAZADO o SUSPENDIDO.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['nullable', Rule::in(['SOLICITADO', 'APROBADO', 'RECHAZADO', 'SUSPENDIDO'])]]);

        return response()->json(['data' => DB::table('convenio_interlinea')->where('tipo', 'ENTREGA')->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->orderByDesc('solicitado_en')->get()->map(fn ($c) => Interlinea::convenioJson($c))]);
    }

    /** Aprobar: cliente corporativo a crédito (existente o nuevo), servicio y ciudades que se atienden. */
    public function aprobar(Request $request, int $convenio): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'convenio.gestionar', null);
        if (is_array($request->input('ciudades'))) {
            $request->merge(['ciudades' => array_map(fn ($c) => strtoupper(trim((string) $c)), $request->input('ciudades'))]);
        }
        $d = $request->validate([
            'cliente_id' => ['nullable', 'integer', 'exists:cliente,id'],
            'limite_credito' => ['required_without:cliente_id', 'nullable', 'numeric', 'min:1'],
            'servicio_id' => ['required', 'integer', Rule::exists('servicio', 'id')->where('activo', true)],
            /** Códigos de ciudad (CBB, LPB…). */
            'ciudades' => ['required', 'array', 'min:1'], 'ciudades.*' => ['string', 'size:3', Rule::exists('ciudad', 'codigo')],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ]);
        DB::table('convenio_interlinea')->where('id', $convenio)->where('tipo', 'ENTREGA')->firstOrFail();

        return response()->json(['data' => Interlinea::convenioJson($this->convenios->aprobar($convenio, $d, $request->user()))]);
    }

    /** RECHAZADO (si estaba solicitado), SUSPENDIDO (si estaba aprobado) o APROBADO (reactivar). */
    public function estado(Request $request, int $convenio): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'convenio.gestionar', null);
        $d = $request->validate(['estado' => ['required', Rule::in(['RECHAZADO', 'SUSPENDIDO', 'APROBADO'])], 'motivo' => ['nullable', 'string', 'max:500']]);
        DB::table('convenio_interlinea')->where('id', $convenio)->where('tipo', 'ENTREGA')->firstOrFail();

        return response()->json(['data' => Interlinea::convenioJson($this->convenios->cambiarEstado($convenio, $d['estado'], $d['motivo'] ?? null, $request->user()))]);
    }

    #[QueryParameter('estado', type: 'string', description: 'SOLICITADO (por defecto), ACEPTADO o RECHAZADO.')]
    public function envios(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['nullable', Rule::in(['SOLICITADO', 'ACEPTADO', 'RECHAZADO'])]]);

        return response()->json(['data' => $this->interior->bandeja($f['estado'] ?? null)]);
    }

    /** Aceptar: crea la guía propia en la sucursal que recibe los bultos. */
    public function aceptar(Request $request, int $envio): JsonResponse
    {
        $d = $request->validate(['sucursal_id' => ['required', 'integer', 'exists:branches,id']]);
        $this->exigirPermisoEnSucursal($request, 'convenio.gestionar', $d['sucursal_id']);

        return response()->json(['data' => $this->interior->aceptar($envio, Branch::findOrFail($d['sucursal_id']), $request->user())]);
    }

    public function rechazar(Request $request, int $envio): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:300']]);

        return response()->json(['data' => $this->interior->rechazar($envio, $d['motivo'], $request->user())]);
    }
}
