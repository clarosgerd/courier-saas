<?php

namespace App\Support\Log;

use App\Models\Branch;
use App\Models\Chat;
use App\Models\ChatMensaje;
use App\Models\Jornada;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Chat entre la central (StageLOG) y cada mensajero (StageMESSENGER): una conversación abierta por
 * mensajero y sucursal. Mensajes de texto, foto, audio o ubicación; "leído" cuando la otra parte
 * abre la conversación.
 */
class ChatMensajeros
{
    /** La conversación abierta del mensajero (la crea si no hay), en la sucursal de su jornada. */
    public function delMensajero(User $mensajero, ?int $sucursalId = null): Chat
    {
        $sucursalId ??= Jornada::where('user_id', $mensajero->id)->where('estado', 'ABIERTA')->latest('id')->value('sucursal_id')
            ?? $mensajero->sucursales()->value('branches.id')
            ?? Branch::orderBy('id')->value('id');

        return Chat::firstOrCreate(['user_id' => $mensajero->id, 'sucursal_id' => $sucursalId, 'abierto' => true]);
    }

    /** @param  array{texto?: string|null, lat?: float|null, lng?: float|null}  $d */
    public function enviar(Chat $chat, string $autorTipo, User $autor, array $d, ?UploadedFile $adjunto = null): ChatMensaje
    {
        $tipo = match (true) {
            $adjunto && str_starts_with((string) $adjunto->getMimeType(), 'image/') => 'FOTO',
            (bool) $adjunto => 'AUDIO',
            isset($d['lat'], $d['lng']) => 'UBICACION',
            default => 'TEXTO',
        };

        return ChatMensaje::create([
            'chat_id' => $chat->id, 'autor_tipo' => $autorTipo, 'autor_id' => $autor->id, 'tipo' => $tipo,
            'texto' => $tipo === 'UBICACION' ? sprintf('%F,%F', $d['lat'], $d['lng']) : ($d['texto'] ?? null),
            'adjunto_url' => $adjunto?->store("chats/{$chat->id}", 'local'),
            'enviado_en' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    /** Mensajes de la conversación; marca como leídos los de la otra parte. */
    public function mensajes(Chat $chat, string $lector, ?int $desdeId = null): array
    {
        ChatMensaje::where('chat_id', $chat->id)->where('autor_tipo', '<>', $lector)->whereNull('leido_en')
            ->update(['leido_en' => now()->format('Y-m-d H:i:s')]);

        return ChatMensaje::with('autor:id,name')->where('chat_id', $chat->id)->when($desdeId, fn ($q, $id) => $q->where('id', '>', $id))
            ->orderBy('id')->limit(500)->get()->map(fn (ChatMensaje $m) => self::json($m))->values()->all();
    }

    public static function json(ChatMensaje $m): array
    {
        $ubicacion = $m->tipo === 'UBICACION' && $m->texto ? array_map('floatval', explode(',', $m->texto)) : null;

        return [
            'id' => $m->id,
            /** MENSAJERO o CENTRAL. */
            'autor' => $m->autor_tipo,
            'autor_nombre' => $m->autor?->name,
            /** TEXTO, FOTO, AUDIO o UBICACION. */
            'tipo' => $m->tipo,
            'texto' => $m->tipo === 'UBICACION' ? null : $m->texto,
            'ubicacion' => $ubicacion ? ['lat' => $ubicacion[0], 'lng' => $ubicacion[1]] : null,
            'tiene_adjunto' => (bool) $m->adjunto_url,
            'enviado_en' => Calendario::local($m->getRawOriginal('enviado_en'), 'Y-m-d H:i:s'),
            'leido_en' => $m->leido_en ? Calendario::local($m->getRawOriginal('leido_en'), 'Y-m-d H:i:s') : null,
        ];
    }

    /** Lista de conversaciones abiertas para la central: mensajero, último mensaje y no leídos. */
    public function lista(?array $sucursales): array
    {
        $chats = Chat::with('user:id,name')->where('abierto', true)
            ->when($sucursales !== null, fn ($q) => $q->whereIn('sucursal_id', $sucursales))
            ->addSelect(['chat.*',
                'no_leidos' => DB::table('chat_mensaje')->selectRaw('count(*)')->whereColumn('chat_mensaje.chat_id', 'chat.id')
                    ->where('autor_tipo', 'MENSAJERO')->whereNull('leido_en'),
                'ultimo_id' => DB::table('chat_mensaje')->selectRaw('max(id)')->whereColumn('chat_mensaje.chat_id', 'chat.id'),
            ])->get();
        $ultimos = ChatMensaje::with('autor:id,name')->whereIn('id', $chats->pluck('ultimo_id')->filter())->get()->keyBy('id');

        return $chats->map(fn (Chat $c) => [
            'id' => $c->id, 'sucursal_id' => $c->sucursal_id,
            'mensajero' => $c->user ? ['id' => $c->user->id, 'nombre' => $c->user->name] : null,
            'no_leidos' => (int) $c->no_leidos,
            'ultimo' => isset($ultimos[$c->ultimo_id]) ? self::json($ultimos[$c->ultimo_id]) : null,
        ])->sortByDesc(fn ($c) => $c['ultimo']['enviado_en'] ?? '')->values()->all();
    }
}
