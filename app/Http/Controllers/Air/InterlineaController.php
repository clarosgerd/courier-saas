<?php

namespace App\Http\Controllers\Air;

use App\Http\Controllers\Controller;
use App\Models\Guia;
use App\Support\Air\Interlinea;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageAIR · Interlínea con couriers de la plataforma (lado de la aerolínea).
 *
 * Convenios: el courier lo pide desde su StageLOG (vinculando su transportista); acá se aprueba
 * atándolo a su cliente corporativo a crédito (o creándolo con su NIT y una línea de crédito) y al
 * servicio aéreo cuya tarifa se cobra; se rechaza, se suspende o se reactiva. Con el convenio
 * aprobado, cada despacho del courier genera sola su AWB a crédito (cada saca es una pieza con el
 * código de su etiqueta) y sigue el flujo normal de vuelos. En destino (AIR-07, pestaña
 * Interlínea), las sacas se entregan al mensajero del courier leyéndolas todas, con su firma.
 */
#[Group('AIR-08 Interlínea con couriers', weight: 8)]
class InterlineaController extends Controller
{
    public function __construct(private Interlinea $interlinea) {}

    #[QueryParameter('estado', type: 'string', description: 'SOLICITADO, APROBADO, RECHAZADO o SUSPENDIDO.')]
    public function convenios(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['nullable', Rule::in(['SOLICITADO', 'APROBADO', 'RECHAZADO', 'SUSPENDIDO'])]]);
        $this->exigirPermisoSobreRegistro($request, 'aire.interlinea', null);

        return response()->json(['data' => DB::table('convenio_interlinea')->where('tipo', 'AEREO')->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->orderByDesc('solicitado_en')->get()->map(fn ($c) => Interlinea::convenioJson($c))]);
    }

    /** Aprobar: con un cliente corporativo a crédito existente o creándolo (NIT del courier y `limite_credito`). */
    public function aprobar(Request $request, int $convenio): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'aire.interlinea', null);
        $d = $request->validate([
            'cliente_id' => ['nullable', 'integer', 'exists:cliente,id'],
            'limite_credito' => ['required_without:cliente_id', 'nullable', 'numeric', 'min:1'],
            'servicio_id' => ['required', 'integer', Rule::exists('servicio', 'id')->where('ambito', 'AEREO')->where('activo', true)],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => Interlinea::convenioJson($this->interlinea->aprobar($convenio, $d, $request->user()))]);
    }

    /** RECHAZADO (si estaba solicitado), SUSPENDIDO (si estaba aprobado) o APROBADO (reactivar uno suspendido). */
    public function estado(Request $request, int $convenio): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'aire.interlinea', null);
        $d = $request->validate(['estado' => ['required', Rule::in(['RECHAZADO', 'SUSPENDIDO', 'APROBADO'])], 'motivo' => ['nullable', 'string', 'max:500']]);

        return response()->json(['data' => Interlinea::convenioJson($this->interlinea->cambiarEstado($convenio, $d['estado'], $d['motivo'] ?? null, $request->user()))]);
    }

    /** Pestaña Interlínea: sacas para entregar al courier en este aeropuerto. */
    #[QueryParameter('sucursal_id', type: 'int', required: true, description: 'Aeropuerto de destino.')]
    public function entregas(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer']]);
        $this->exigirPermisoEnSucursal($request, 'aire.interlinea', (int) $f['sucursal_id']);

        return response()->json(['data' => $this->interlinea->porEntregar((int) $f['sucursal_id'])]);
    }

    /** Entregar al mensajero del courier (multipart): todas las sacas leídas y su firma. */
    public function entregar(Request $request, string $guia): JsonResponse
    {
        $g = Guia::where('tipo', 'AWB')->findOrFail($guia);
        $this->exigirPermisoEnSucursal($request, 'aire.interlinea', $g->sucursal_destino_id);
        $d = $request->validate([
            'receptor_nombre' => ['required', 'string', 'max:150'], 'receptor_doc' => ['required', 'string', 'max:20'],
            /** Códigos leídos de las sacas: tienen que ser todas. */
            'sacas' => ['required', 'array', 'min:1'], 'sacas.*' => ['string', 'max:60'],
            'firma' => ['required', 'image', 'max:2048'],
        ]);
        $firma = $request->file('firma')->store("interlinea/{$g->id}", 'local');

        return response()->json(['data' => $this->interlinea->entregar($g, $d, $firma, $request->user())]);
    }
}
