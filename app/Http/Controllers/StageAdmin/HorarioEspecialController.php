<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\RecojoHorarioEspecial;
use App\Support\Log\RecojosLog;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-10 Clientes, bandeja de "horarios especiales" de recojo que pidieron los clientes
 * desde StageCLI (fuera de sus ventanas asignadas). Aprobar mueve el recojo a ese horario, autorizado
 * fuera de ventana; rechazar lo deja como estaba, con la respuesta.
 */
#[Group('ADM-10 Clientes', weight: 10)]
class HorarioEspecialController extends Controller
{
    #[QueryParameter('estado', type: "'PENDIENTE'|'APROBADO'|'RECHAZADO'|'CANCELADO'", description: 'Default PENDIENTE.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['sometimes', Rule::in(['PENDIENTE', 'APROBADO', 'RECHAZADO', 'CANCELADO'])]]);
        $lista = RecojoHorarioEspecial::with(['solicitud.cliente:id,codigo,nombre', 'solicitud.direccion:id,alias,calle,numero', 'pedidoPor:id,nombre'])
            ->where('estado', $f['estado'] ?? 'PENDIENTE')->orderBy('created_at')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn (RecojoHorarioEspecial $h) => $this->json($h))->values()]);
    }

    public function aprobar(Request $request, RecojoHorarioEspecial $horario): JsonResponse
    {
        $this->exigirPendiente($horario);
        DB::transaction(function () use ($horario, $request) {
            // Otro horario: vuelve a la bolsa; si ya lo tenía un mensajero, se le saca la tarea.
            app(RecojosLog::class)->tareaActiva($horario->solicitud)
                ?->update(['estado' => 'CANCELADA', 'cerrada_en' => now()->format('Y-m-d H:i:s'), 'observaciones' => 'Horario especial aprobado: vuelve a la bolsa']);
            $horario->solicitud->update([
                'ventana_desde' => substr((string) $horario->getRawOriginal('desde'), 0, 19),
                'ventana_hasta' => substr((string) $horario->getRawOriginal('hasta'), 0, 19),
                'fuera_ventana_autorizado_por' => $request->user()->id,
                'estado' => 'PUBLICADA', 'aceptada_por' => null, 'aceptada_en' => null, 'publicada_en' => RecojosLog::ahoraLocal(),
            ]);
            $horario->update(['estado' => 'APROBADO', 'resuelto_por' => $request->user()->id, 'resuelto_en' => now()->format('Y-m-d H:i:s')]);
        });

        return response()->json(['data' => $this->json($horario->fresh(['solicitud.cliente', 'solicitud.direccion', 'pedidoPor']))]);
    }

    public function rechazar(Request $request, RecojoHorarioEspecial $horario): JsonResponse
    {
        $this->exigirPendiente($horario);
        $d = $request->validate(['respuesta' => ['required', 'string', 'max:300']]);
        $horario->update(['estado' => 'RECHAZADO', 'respuesta' => $d['respuesta'], 'resuelto_por' => $request->user()->id, 'resuelto_en' => now()->format('Y-m-d H:i:s')]);

        return response()->json(['data' => $this->json($horario->fresh(['solicitud.cliente', 'solicitud.direccion', 'pedidoPor']))]);
    }

    private function exigirPendiente(RecojoHorarioEspecial $h): void
    {
        if ($h->estado !== 'PENDIENTE') {
            throw ValidationException::withMessages(['horario' => 'Ese pedido ya fue resuelto.']);
        }
        if (! in_array($h->solicitud->estado, ['PUBLICADA', 'ACEPTADA', 'ASIGNADA'], true)) {
            throw ValidationException::withMessages(['horario' => 'El recojo ya no se puede cambiar.']);
        }
    }

    private function json(RecojoHorarioEspecial $h): array
    {
        $s = $h->solicitud;

        return [
            'id' => $h->id,
            'estado' => $h->estado,
            'cliente' => $s?->cliente ? ['id' => $s->cliente->id, 'codigo' => $s->cliente->codigo, 'nombre' => $s->cliente->nombre] : null,
            'pedido_por' => $h->pedidoPor?->nombre,
            'recojo' => $s ? [
                'id' => $s->id, 'estado' => $s->estado,
                'direccion' => $s->direccion ? trim(($s->direccion->alias ? "{$s->direccion->alias}: " : '').$s->direccion->calle.' '.$s->direccion->numero) : null,
                'desde' => substr((string) $s->getRawOriginal('ventana_desde'), 0, 16), 'hasta' => substr((string) $s->getRawOriginal('ventana_hasta'), 0, 16),
            ] : null,
            'pedido' => ['desde' => substr((string) $h->getRawOriginal('desde'), 0, 16), 'hasta' => substr((string) $h->getRawOriginal('hasta'), 0, 16), 'motivo' => $h->motivo],
            'respuesta' => $h->respuesta,
            'creado_en' => $h->created_at?->toIso8601String(),
        ];
    }
}
