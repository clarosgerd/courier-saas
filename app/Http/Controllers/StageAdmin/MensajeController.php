<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Web\MensajesContacto;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-23 Mensajes de contacto.
 *
 * Bandeja tipo correo con lo que llega de Contáctenos (WEB-06) y de las solicitudes corporativas
 * (WEB-05): asunto, nombre, primera línea, hace cuánto y estado (Nuevo, En atención, Respondido,
 * Cerrado, Spam), con filtros. Detalle con los datos de contacto, la guía consultada y su estado, el
 * cliente si se lo identificó, el adjunto y las respuestas. Asignar, responder por correo o WhatsApp
 * (o nota interna), cerrar o marcar como spam; la solicitud corporativa trae los datos para el alta
 * del cliente (ADM-10). Indicadores: respuesta promedio y sin responder hace más de 24 h.
 */
#[Group('ADM-23 Mensajes de contacto', weight: 23)]
class MensajeController extends Controller
{
    public function __construct(private MensajesContacto $mensajes) {}

    #[QueryParameter('asunto', type: 'string')]
    #[QueryParameter('estado', type: 'string', description: 'NUEVO, EN_ATENCION, RESPONDIDO, CERRADO o SPAM. Sin estado: todos menos spam.')]
    #[QueryParameter('responsable_id', type: 'int')]
    #[QueryParameter('desde', type: 'string')]
    #[QueryParameter('hasta', type: 'string')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['asunto' => ['nullable', Rule::in(array_keys(MensajesContacto::ASUNTOS))],
            'estado' => ['nullable', Rule::in(['NUEVO', 'EN_ATENCION', 'RESPONDIDO', 'CERRADO', 'SPAM'])], 'responsable_id' => ['nullable', 'integer'],
            'desde' => ['nullable', 'date'], 'hasta' => ['nullable', 'date']]);
        $lista = DB::table('mensaje_contacto')
            ->when($f['asunto'] ?? null, fn ($q, $a) => $q->where('asunto', $a))
            ->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e), fn ($q) => $q->where('estado', '<>', 'SPAM'))
            ->when($f['responsable_id'] ?? null, fn ($q, $r) => $q->where('responsable_id', $r))
            ->when($f['desde'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($f['hasta'] ?? null, fn ($q, $h) => $q->where('created_at', '<', date('Y-m-d', strtotime("{$h} +1 day"))))
            ->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn ($m) => MensajesContacto::json($m))->values(), 'meta' => $this->mensajes->indicadores()]);
    }

    public function show(int $mensaje): JsonResponse
    {
        return response()->json(['data' => MensajesContacto::json($this->mensajes->obtener($mensaje), true)]);
    }

    public function adjunto(int $mensaje)
    {
        return MensajesContacto::adjunto($this->mensajes->obtener($mensaje));
    }

    /** Asignar a un usuario (null = sin asignar). */
    public function asignar(Request $request, int $mensaje): JsonResponse
    {
        $d = $request->validate(['user_id' => ['nullable', 'integer', 'exists:users,id']]);

        return response()->json(['data' => MensajesContacto::json($this->mensajes->asignar($mensaje, $d['user_id'] ?? null), true)]);
    }

    /** Responder por EMAIL o WHATSAPP, o dejar una NOTA interna. */
    public function responder(Request $request, int $mensaje): JsonResponse
    {
        $d = $request->validate(['canal' => ['required', Rule::in(['EMAIL', 'WHATSAPP', 'NOTA'])], 'texto' => ['required', 'string', 'max:3000']]);

        return response()->json(['data' => MensajesContacto::json($this->mensajes->responder($mensaje, $d['canal'], $d['texto'], $request->user()), true)]);
    }

    /** Cerrar, marcar como spam o volver a "En atención". */
    public function estado(Request $request, int $mensaje): JsonResponse
    {
        $d = $request->validate(['estado' => ['required', Rule::in(['EN_ATENCION', 'CERRADO', 'SPAM'])]]);

        return response()->json(['data' => MensajesContacto::json($this->mensajes->cambiarEstado($mensaje, $d['estado']), true)]);
    }
}
