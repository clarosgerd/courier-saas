<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\StageCli\ServiciosController;
use App\Jobs\SendWhatsAppPlantilla;
use App\Models\ClienteServicio;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-10 Clientes, bandeja de "Alta de servicio": los servicios con revisión manual
 * (ADM-07 `requiere_habilitacion` + `habilitacion = MANUAL`) que pidieron los clientes desde StageCLI.
 * Aprobar lo habilita para ese cliente; rechazar, con el motivo. Se le avisa por WhatsApp.
 */
#[Group('ADM-10 Clientes', weight: 10)]
class SolicitudServicioController extends Controller
{
    #[QueryParameter('estado', type: "'PENDIENTE'|'ACTIVO'|'RECHAZADO'|'SUSPENDIDO'", description: 'Default PENDIENTE.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['sometimes', Rule::in(['PENDIENTE', 'ACTIVO', 'RECHAZADO', 'SUSPENDIDO'])]]);
        $lista = ClienteServicio::with(['cliente:id,codigo,nombre', 'servicio:id,codigo,nombre', 'ciudadOrigen:id,nombre', 'solicitadoPor:id,nombre'])
            ->where('estado', $f['estado'] ?? 'PENDIENTE')->orderBy('created_at')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn (ClienteServicio $c) => $this->json($c))->values()]);
    }

    public function aprobar(Request $request, ClienteServicio $solicitud): JsonResponse
    {
        $this->exigirEstado($solicitud, 'PENDIENTE');
        $solicitud->update(['estado' => 'ACTIVO', 'resuelto_por' => $request->user()->id, 'resuelto_en' => now()->format('Y-m-d H:i:s'), 'motivo_rechazo' => null]);
        $this->avisar($solicitud, 'plantilla_servicio_habilitado');

        return response()->json(['data' => $this->json($solicitud->fresh(['cliente', 'servicio', 'ciudadOrigen', 'solicitadoPor']))]);
    }

    public function rechazar(Request $request, ClienteServicio $solicitud): JsonResponse
    {
        $this->exigirEstado($solicitud, 'PENDIENTE');
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        $solicitud->update(['estado' => 'RECHAZADO', 'motivo_rechazo' => $d['motivo'], 'resuelto_por' => $request->user()->id, 'resuelto_en' => now()->format('Y-m-d H:i:s')]);
        $this->avisar($solicitud, 'plantilla_servicio_rechazado', [$d['motivo']]);

        return response()->json(['data' => $this->json($solicitud->fresh(['cliente', 'servicio', 'ciudadOrigen', 'solicitadoPor']))]);
    }

    /** Suspender un servicio habilitado (deja de ofrecérselo al cliente). */
    public function suspender(Request $request, ClienteServicio $solicitud): JsonResponse
    {
        $this->exigirEstado($solicitud, 'ACTIVO');
        $solicitud->update(['estado' => 'SUSPENDIDO', 'resuelto_por' => $request->user()->id, 'resuelto_en' => now()->format('Y-m-d H:i:s')]);

        return response()->json(['data' => $this->json($solicitud->fresh(['cliente', 'servicio', 'ciudadOrigen', 'solicitadoPor']))]);
    }

    private function exigirEstado(ClienteServicio $c, string $estado): void
    {
        if ($c->estado !== $estado) {
            throw ValidationException::withMessages(['solicitud' => "La solicitud está {$c->estado}."]);
        }
    }

    private function avisar(ClienteServicio $c, string $plantilla, array $extra = []): void
    {
        $celular = $c->solicitadoPor?->celular ?: $c->cliente?->celular;
        if ($celular) {
            SendWhatsAppPlantilla::dispatch($celular, $plantilla, [(string) $c->servicio?->nombre, (string) (tenant('name') ?? config('app.name')), ...$extra]);
        }
    }

    private function json(ClienteServicio $c): array
    {
        return [
            ...ServiciosController::json($c),
            'cliente' => $c->cliente ? ['id' => $c->cliente->id, 'codigo' => $c->cliente->codigo, 'nombre' => $c->cliente->nombre] : null,
        ];
    }
}
