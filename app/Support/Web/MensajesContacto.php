<?php

namespace App\Support\Web;

use App\Jobs\SendWhatsAppPlantilla;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * StageWEB · WEB-05/06 → StageADMIN · ADM-23 Mensajes de contacto.
 *
 * Contáctenos (consulta, cotización para empresa, reclamo, sugerencia, trabaja con nosotros, otro) y
 * "Quiero una cuenta corporativa" llegan a una bandeja tipo correo con su número de seguimiento
 * (MSG-000123). Se asignan a un usuario, se responden por correo o WhatsApp (o se deja una nota),
 * se cierran o se marcan como spam; la solicitud corporativa trae los datos para dar de alta al
 * cliente (ADM-10). Indicadores: tiempo promedio de primera respuesta y sin responder hace más de 24 h.
 */
class MensajesContacto
{
    public const ASUNTOS = ['CONSULTA' => 'Consulta', 'COTIZACION_EMPRESA' => 'Cotización para empresa', 'RECLAMO' => 'Reclamo', 'SUGERENCIA' => 'Sugerencia',
        'TRABAJO' => 'Trabaja con nosotros', 'OTRO' => 'Otro', 'CUENTA_CORPORATIVA' => 'Cuenta corporativa'];

    public function crear(array $d, string $asunto, ?UploadedFile $adjunto, ?string $ip): object
    {
        $cliente = DB::table('cliente')->where(fn ($q) => $q->when($d['celular'] ?? null, fn ($w, $c) => $w->orWhere('celular', $c))
            ->when($d['email'] ?? null, fn ($w, $e) => $w->orWhereRaw('lower(email) = lower(?)', [$e])))
            ->when(empty($d['celular']) && empty($d['email']), fn ($q) => $q->whereRaw('false'))->value('id');
        $id = DB::table('mensaje_contacto')->insertGetId([
            'codigo' => 'TMP-'.bin2hex(random_bytes(6)), 'asunto' => $asunto, 'nombre' => $d['nombre'], 'email' => $d['email'] ?? null, 'celular' => $d['celular'] ?? null,
            'ciudad' => $d['ciudad'] ?? null, 'guia_numero' => $d['guia_numero'] ?? null, 'mensaje' => $d['mensaje'] ?? null, 'datos' => isset($d['datos']) ? json_encode($d['datos']) : null,
            'cliente_id' => $cliente, 'ip' => $ip, 'created_at' => now()->format('Y-m-d H:i:s'),
        ]);
        DB::table('mensaje_contacto')->where('id', $id)->update(['codigo' => 'MSG-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT),
            'adjunto_url' => $adjunto?->store("contacto/{$id}", 'local')]);

        return DB::table('mensaje_contacto')->find($id);
    }

    public function asignar(int $id, ?int $userId): object
    {
        $m = $this->obtener($id);
        DB::table('mensaje_contacto')->where('id', $m->id)->update(['responsable_id' => $userId, 'estado' => $m->estado === 'NUEVO' && $userId ? 'EN_ATENCION' : $m->estado]);

        return $this->obtener($id);
    }

    /** Responder por correo o WhatsApp (o una nota interna). */
    public function responder(int $id, string $canal, string $texto, User $u): object
    {
        $m = $this->obtener($id);
        if ($canal === 'EMAIL') {
            $m->email ?: throw ValidationException::withMessages(['canal' => 'El mensaje no tiene correo.']);
            $empresa = (string) (tenant('name') ?? config('app.name'));
            Mail::raw($texto, fn ($mail) => $mail->to($m->email)->subject("{$empresa}: respuesta a tu mensaje {$m->codigo}"));
        }
        if ($canal === 'WHATSAPP') {
            $m->celular ?: throw ValidationException::withMessages(['canal' => 'El mensaje no tiene celular.']);
            SendWhatsAppPlantilla::dispatch($m->celular, 'plantilla_respuesta_contacto', [(string) $m->nombre, $m->codigo, mb_substr($texto, 0, 900)]);
        }
        DB::table('mensaje_respuesta')->insert(['mensaje_id' => $m->id, 'canal' => $canal, 'texto' => $texto, 'user_id' => $u->id, 'created_at' => now()->format('Y-m-d H:i:s')]);
        if ($canal !== 'NOTA') {
            DB::table('mensaje_contacto')->where('id', $m->id)->update(['estado' => in_array($m->estado, ['CERRADO', 'SPAM'], true) ? $m->estado : 'RESPONDIDO',
                'primera_respuesta_en' => $m->primera_respuesta_en ?? now()->format('Y-m-d H:i:s'), 'responsable_id' => $m->responsable_id ?? $u->id]);
        }

        return $this->obtener($id);
    }

    public function cambiarEstado(int $id, string $estado): object
    {
        $this->obtener($id);
        DB::table('mensaje_contacto')->where('id', $id)->update(['estado' => $estado, 'cerrado_en' => in_array($estado, ['CERRADO', 'SPAM'], true) ? now()->format('Y-m-d H:i:s') : null]);

        return $this->obtener($id);
    }

    /** Tiempo promedio de la primera respuesta (horas) y mensajes sin responder hace más de 24 h. */
    public function indicadores(): array
    {
        $limite = now()->subDay()->format('Y-m-d H:i:s');
        $prom = DB::table('mensaje_contacto')->whereNotNull('primera_respuesta_en')
            ->selectRaw('avg(extract(epoch from (primera_respuesta_en - created_at)) / 3600) as h')->value('h');

        return ['promedio_respuesta_horas' => $prom !== null ? round((float) $prom, 1) : null,
            'sin_responder_24h' => DB::table('mensaje_contacto')->whereIn('estado', ['NUEVO', 'EN_ATENCION'])->whereNull('primera_respuesta_en')->where('created_at', '<', $limite)->count(),
            'nuevos' => DB::table('mensaje_contacto')->where('estado', 'NUEVO')->count()];
    }

    public function obtener(int $id): object
    {
        return DB::table('mensaje_contacto')->find($id) ?? abort(404);
    }

    public static function json(object $m, bool $detalle = false): array
    {
        $iso = fn ($v) => $v ? str_replace(' ', 'T', substr((string) $v, 0, 19)).'Z' : null;
        $datos = $m->datos ? json_decode($m->datos, true) : null;

        return [
            'id' => $m->id, 'codigo' => $m->codigo, 'asunto' => $m->asunto, 'asunto_nombre' => self::ASUNTOS[$m->asunto] ?? $m->asunto,
            'nombre' => $m->nombre, 'email' => $m->email, 'celular' => $m->celular, 'ciudad' => $m->ciudad, 'estado' => $m->estado,
            'primera_linea' => mb_substr((string) ($m->mensaje ?? ($datos['razon_social'] ?? '')), 0, 120),
            'responsable' => $m->responsable_id ? DB::table('users')->where('id', $m->responsable_id)->value('name') : null,
            'creado_en' => $iso($m->created_at),
            'hace_horas' => (int) floor((strtotime(now()->format('Y-m-d H:i:s')) - strtotime(substr((string) $m->created_at, 0, 19))) / 3600),
            ...($detalle ? [
                'mensaje' => $m->mensaje, 'guia_numero' => $m->guia_numero,
                'guia' => $m->guia_numero && ctype_digit((string) $m->guia_numero) ? DB::table('guia')->join('estado_tracking', 'estado_tracking.codigo', '=', 'guia.estado')
                    ->where('guia.numero', (int) $m->guia_numero)->first(['guia.id', 'guia.numero', 'guia.estado', 'estado_tracking.nombre_publico']) : null,
                'cliente' => $m->cliente_id ? DB::table('cliente')->where('id', $m->cliente_id)->first(['id', 'nombre', 'nit', 'nro_documento']) : null,
                'tiene_adjunto' => (bool) $m->adjunto_url, 'datos' => $datos,
                /** Solicitud corporativa: los datos para abrir el alta del cliente (ADM-10). */
                'alta_cliente' => $m->asunto === 'CUENTA_CORPORATIVA' && $datos ? ['tipo_persona' => 'CORPORATIVO', 'nombre' => $datos['razon_social'] ?? null,
                    'razon_social' => $datos['razon_social'] ?? null, 'nit' => $datos['nit'] ?? null, 'email' => $m->email, 'celular' => $m->celular] : null,
                'respuestas' => DB::table('mensaje_respuesta')->leftJoin('users', 'users.id', '=', 'mensaje_respuesta.user_id')->where('mensaje_id', $m->id)
                    ->orderBy('mensaje_respuesta.id')->get(['mensaje_respuesta.canal', 'mensaje_respuesta.texto', 'mensaje_respuesta.created_at', 'users.name as usuario'])
                    ->map(fn ($r) => ['canal' => $r->canal, 'texto' => $r->texto, 'usuario' => $r->usuario, 'en' => $iso($r->created_at)])->values(),
            ] : []),
        ];
    }

    public static function adjunto(object $m)
    {
        return Storage::disk('local')->response($m->adjunto_url ?? abort(404));
    }
}
