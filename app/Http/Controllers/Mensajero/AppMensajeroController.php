<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Models\ChatMensaje;
use App\Support\Log\ChatMensajeros;
use App\Support\Log\PosicionesMensajero;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * App del mensajero (StageMESSENGER): reporte de posición y chat con la central. Como el resto de
 * su app, desde el celular aprobado (`X-Dispositivo`).
 */
#[Group('MSG · App del mensajero', weight: 50)]
class AppMensajeroController extends Controller
{
    /**
     * Reportar posiciones (cada 30–60 s durante la jornada). En lote: si el celular estuvo sin señal,
     * manda todo lo acumulado (hasta 500 puntos).
     */
    #[BodyParameter('posiciones', type: 'list<array{lat: float, lng: float, registrado_en: string, precision_m?: float, velocidad_kmh?: float, bateria?: int}>', description: '`registrado_en` en ISO 8601 con zona (la hora del celular cuando tomó el punto).', required: true)]
    public function posiciones(Request $request, PosicionesMensajero $gps): JsonResponse
    {
        $d = $request->validate([
            'posiciones' => ['required', 'array', 'min:1', 'max:500'],
            'posiciones.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'posiciones.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'posiciones.*.registrado_en' => ['required', 'date', 'before_or_equal:+5 minutes', 'after:-2 days'],
            'posiciones.*.precision_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'posiciones.*.velocidad_kmh' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'posiciones.*.bateria' => ['nullable', 'integer', 'between:0,100'],
        ]);

        return response()->json(['data' => ['recibidas' => $gps->registrar($request->user(), $d['posiciones'])]]);
    }

    /** Mi conversación con la central (la abre si no hay) y sus mensajes. */
    #[QueryParameter('desde_id', type: 'int', description: 'Solo los mensajes posteriores (para refrescar).')]
    public function chat(Request $request, ChatMensajeros $chats): JsonResponse
    {
        $d = $request->validate(['desde_id' => ['sometimes', 'integer']]);
        $chat = $chats->delMensajero($request->user());

        return response()->json(['data' => ['chat_id' => $chat->id, 'mensajes' => $chats->mensajes($chat, 'MENSAJERO', $d['desde_id'] ?? null)]]);
    }

    /** Escribirle a la central: texto, foto, audio (`adjunto`) o la ubicación (`lat`/`lng`). */
    #[BodyParameter('texto', type: 'string|null')]
    #[BodyParameter('adjunto', type: 'string', format: 'binary', description: 'Foto (JPG/PNG/WEBP) o nota de voz (MP3/M4A/OGG/WEBM), hasta 5 MB.')]
    #[BodyParameter('lat', type: 'float|null')]
    #[BodyParameter('lng', type: 'float|null')]
    public function enviar(Request $request, ChatMensajeros $chats): JsonResponse
    {
        $d = self::validarMensaje($request);
        $m = $chats->enviar($chats->delMensajero($request->user()), 'MENSAJERO', $request->user(), $d, $request->file('adjunto'));

        return response()->json(['data' => ChatMensajeros::json($m)], 201);
    }

    public function adjunto(Request $request, int $mensaje): StreamedResponse
    {
        $m = ChatMensaje::whereHas('chat', fn ($q) => $q->where('user_id', $request->user()->id))->whereNotNull('adjunto_url')->findOrFail($mensaje);
        abort_unless(Storage::disk('local')->exists($m->adjunto_url), 404);

        return Storage::disk('local')->response($m->adjunto_url);
    }

    /** Reglas de un mensaje del chat (las dos partes). */
    public static function validarMensaje(Request $request): array
    {
        return $request->validate([
            'texto' => ['required_without_all:adjunto,lat', 'nullable', 'string', 'max:2000'],
            'adjunto' => ['nullable', 'file', 'max:5120', 'mimetypes:image/jpeg,image/png,image/webp,audio/mpeg,audio/mp4,audio/x-m4a,audio/aac,audio/ogg,audio/webm,video/webm'],
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
        ]);
    }
}
