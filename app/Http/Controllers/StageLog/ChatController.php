<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Mensajero\AppMensajeroController;
use App\Models\Chat;
use App\Models\ChatMensaje;
use App\Models\User;
use App\Support\Log\ChatMensajeros;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * StageLOG · LOG-01 pestaña Chat: conversaciones con los mensajeros (mensajero, último mensaje, no
 * leídos); al abrir una se marcan leídos sus mensajes.
 */
#[Group('LOG-01 Torre de control', weight: 1)]
class ChatController extends Controller
{
    public function __construct(private ChatMensajeros $chats) {}

    #[QueryParameter('sucursal_id', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate(['sucursal_id' => ['sometimes', 'integer']]);
        $permitidas = $this->sucursalesPermitidas($request, 'chat.central');
        $sucursales = isset($d['sucursal_id']) ? [(int) $d['sucursal_id']] : $permitidas;

        return response()->json(['data' => $this->chats->lista($sucursales)]);
    }

    /** Abrir (o traer) la conversación con un mensajero ("Chat" en su tarjeta del mapa). */
    #[BodyParameter('user_id', type: 'int', description: 'El mensajero.', required: true)]
    public function abrir(Request $request): JsonResponse
    {
        $d = $request->validate(['user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('role', 'mensajero')]], ['user_id.exists' => 'No es un mensajero.']);
        $chat = $this->chats->delMensajero(User::find($d['user_id']));
        $this->exigirPermisoSobreRegistro($request, 'chat.central', $chat->sucursal_id);

        return response()->json(['data' => ['chat_id' => $chat->id, 'mensajes' => $this->chats->mensajes($chat, 'CENTRAL')]]);
    }

    #[QueryParameter('desde_id', type: 'int', description: 'Solo los posteriores (para refrescar).')]
    public function mensajes(Request $request, Chat $chat): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'chat.central', $chat->sucursal_id);
        $d = $request->validate(['desde_id' => ['sometimes', 'integer']]);

        return response()->json(['data' => $this->chats->mensajes($chat, 'CENTRAL', $d['desde_id'] ?? null)]);
    }

    #[BodyParameter('texto', type: 'string|null')]
    #[BodyParameter('adjunto', type: 'string', format: 'binary', description: 'Foto o nota de voz, hasta 5 MB.')]
    #[BodyParameter('lat', type: 'float|null', description: 'Mandar una ubicación (lat/lng).')]
    #[BodyParameter('lng', type: 'float|null')]
    public function enviar(Request $request, Chat $chat): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'chat.central', $chat->sucursal_id);
        $d = AppMensajeroController::validarMensaje($request);

        return response()->json(['data' => ChatMensajeros::json($this->chats->enviar($chat, 'CENTRAL', $request->user(), $d, $request->file('adjunto')))], 201);
    }

    public function adjunto(Request $request, Chat $chat, int $mensaje): StreamedResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'chat.central', $chat->sucursal_id);
        $m = ChatMensaje::where('chat_id', $chat->id)->whereNotNull('adjunto_url')->findOrFail($mensaje);
        abort_unless(Storage::disk('local')->exists($m->adjunto_url), 404);

        return Storage::disk('local')->response($m->adjunto_url);
    }
}
