<?php

namespace App\Http\Controllers\StageCli;

use App\Models\ClienteServicio;
use App\Models\Servicio;
use App\Support\Calendario\Calendario;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageCLI · "Alta de servicio" (mockup): algunos servicios (ej. contra entrega, carga) hay que
 * pedirlos. Según cómo lo configuró la empresa (ADM-07), se habilitan solos o los revisa un
 * responsable (capacidad, cobertura, condiciones). Los que no se piden están disponibles siempre.
 */
#[Group('CLI-19 Alta de servicio', weight: 19)]
class ServiciosController extends CliController
{
    /** Servicios visibles con su estado para el cliente: DISPONIBLE, HABILITADO, PENDIENTE, RECHAZADO o SOLICITABLE. */
    public function index(Request $request): JsonResponse
    {
        $cliente = $this->cliente($request);
        $pedidos = ClienteServicio::where('cliente_id', $cliente->id)->orderByDesc('id')->get()->unique('servicio_id')->keyBy('servicio_id');

        return response()->json(['data' => Servicio::where('activo', true)->where('visible_cliente', true)->orderBy('nombre')->get()
            ->map(function (Servicio $s) use ($pedidos) {
                $pedido = $pedidos[$s->id] ?? null;

                return [
                    'id' => $s->id, 'codigo' => $s->codigo, 'nombre' => $s->nombre, 'ambito' => $s->ambito, 'horas_compromiso' => $s->horas_compromiso,
                    'requiere_habilitacion' => (bool) $s->requiere_habilitacion,
                    /** AUTOMATICA ("Habilitación automática") o MANUAL ("Revisión manual", hasta 4 horas hábiles). */
                    'habilitacion' => $s->requiere_habilitacion ? $s->habilitacion : null,
                    'estado' => match (true) {
                        ! $s->requiere_habilitacion => 'DISPONIBLE',
                        $pedido?->estado === 'ACTIVO' => 'HABILITADO',
                        $pedido?->estado === 'PENDIENTE' => 'PENDIENTE',
                        $pedido?->estado === 'RECHAZADO' => 'RECHAZADO',
                        default => 'SOLICITABLE',
                    },
                    'motivo_rechazo' => $pedido?->estado === 'RECHAZADO' ? $pedido->motivo_rechazo : null,
                ];
            })->values()]);
    }

    public function solicitudes(Request $request): JsonResponse
    {
        $lista = ClienteServicio::with(['servicio:id,codigo,nombre', 'ciudadOrigen:id,nombre', 'solicitadoPor:id,nombre'])
            ->where('cliente_id', $this->cliente($request)->id)->orderByDesc('id')->get();

        return response()->json(['data' => $lista->map(fn (ClienteServicio $c) => self::json($c))->values()]);
    }

    /** "Solicita un nuevo servicio". */
    #[BodyParameter('servicio_id', type: 'int', required: true)]
    #[BodyParameter('ciudad_origen_id', type: 'int', description: 'Ciudad de origen principal.', required: true)]
    #[BodyParameter('destinos', type: 'string', description: 'Destinos frecuentes (ej. "Santa Cruz, Cochabamba y Sucre").', required: true)]
    #[BodyParameter('descripcion', type: 'string', description: 'Cómo va a usar el servicio.', required: true)]
    public function solicitar(Request $request): JsonResponse
    {
        $cu = $this->clienteUsuario($request);
        if (! $cu->es_admin) {
            abort(response()->json(['message' => 'Solo el administrador de la cuenta pide servicios.', 'codigo' => 'SOLO_ADMIN_CUENTA'], 403));
        }
        $d = $request->validate([
            'servicio_id' => ['required', 'integer', Rule::exists('servicio', 'id')->where('activo', true)->where('visible_cliente', true)],
            'ciudad_origen_id' => ['required', 'integer', Rule::exists('ciudad', 'id')],
            'destinos' => ['required', 'string', 'max:300'],
            'descripcion' => ['required', 'string', 'max:1000'],
        ], [], ['ciudad_origen_id' => 'ciudad de origen principal', 'destinos' => 'destinos frecuentes', 'descripcion' => 'descripción']);
        $servicio = Servicio::find($d['servicio_id']);
        if (! $servicio->requiere_habilitacion) {
            throw ValidationException::withMessages(['servicio_id' => "{$servicio->nombre} ya está disponible: no hace falta pedirlo."]);
        }
        $vivo = ClienteServicio::where('cliente_id', $cu->cliente_id)->where('servicio_id', $servicio->id)->whereIn('estado', ['PENDIENTE', 'ACTIVO'])->first();
        if ($vivo) {
            throw ValidationException::withMessages(['servicio_id' => $vivo->estado === 'ACTIVO' ? 'Ya tienes ese servicio habilitado.' : 'Ya lo pediste: está pendiente de aprobación.']);
        }

        $automatica = $servicio->habilitacion === 'AUTOMATICA';
        $pedido = ClienteServicio::create([...$d, 'cliente_id' => $cu->cliente_id, 'solicitado_por' => $cu->id,
            'estado' => $automatica ? 'ACTIVO' : 'PENDIENTE', 'resuelto_en' => $automatica ? now()->format('Y-m-d H:i:s') : null]);
        $pedido->update(['codigo' => 'SOL-SRV-'.str_pad((string) $pedido->id, 5, '0', STR_PAD_LEFT)]);

        return response()->json(['data' => self::json($pedido->fresh(['servicio', 'ciudadOrigen', 'solicitadoPor']))], 201);
    }

    public static function json(ClienteServicio $c): array
    {
        return [
            'id' => $c->id, 'codigo' => $c->codigo,
            'servicio' => $c->servicio ? ['id' => $c->servicio->id, 'codigo' => $c->servicio->codigo, 'nombre' => $c->servicio->nombre] : null,
            /** PENDIENTE ("Pendiente de aprobación"), ACTIVO, RECHAZADO o SUSPENDIDO. */
            'estado' => $c->estado,
            'ciudad_origen' => $c->ciudadOrigen?->nombre, 'destinos' => $c->destinos, 'descripcion' => $c->descripcion,
            'solicitado_por' => $c->solicitadoPor?->nombre,
            'creado_en' => $c->created_at?->toIso8601String(),
            'resuelto_en' => Calendario::localONull($c->getRawOriginal('resuelto_en')),
            'motivo_rechazo' => $c->motivo_rechazo,
        ];
    }
}
