<?php

namespace App\Support\Web;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Database\Models\Domain;

/**
 * StageADMIN · ADM-22 Sitio web: la configuración de StageWEB (el sitio público de la empresa).
 *
 * El sitio vive en el subdominio de la plataforma ({empresa}.courier-saas.test) y, si la empresa
 * quiere, en su dominio propio: se indica el dominio, se crea en el DNS el CNAME hacia la plataforma y
 * el TXT `_stagecargo.{dominio}` con el token, y "Verificar" lo comprueba (Pendiente → Verificado);
 * verificado, el dominio queda registrado para la empresa. Logo y colores vienen de la identidad de
 * marca (ADM-25).
 */
class SitioWeb
{
    public const SECCIONES = ['rastreo', 'accesos', 'servicios', 'banners', 'cobertura', 'empresas', 'como_funciona'];

    public const ACCESOS = ['enviar', 'cotizar', 'recojo', 'sucursal'];

    public function __construct(private VerificadorDominio $dns) {}

    public function obtener(): object
    {
        if (! DB::table('sitio_web')->exists()) {
            DB::table('sitio_web')->insert(['titulo' => (string) tenant('name'), 'redes' => '{}', 'seo' => '{}', 'updated_at' => now()->format('Y-m-d H:i:s'),
                'portada' => json_encode(['titulo' => 'Tus envíos a toda Bolivia, a tiempo', 'subtitulo' => null, 'imagen_url' => null,
                    'accesos' => self::ACCESOS, 'secciones' => self::SECCIONES])]);
        }

        return DB::table('sitio_web')->first();
    }

    public function actualizar(array $d, User $u): object
    {
        $s = $this->obtener();
        $cambios = collect($d)->only(['titulo', 'eslogan', 'telefono', 'whatsapp', 'email_contacto', 'direccion', 'publicado'])->all();
        foreach (['redes', 'seo', 'portada'] as $json) {
            if (array_key_exists($json, $d)) {
                $cambios[$json] = json_encode(array_merge(json_decode($s->{$json}, true) ?: [], $d[$json] ?? []));
            }
        }
        if (array_key_exists('dominio_propio', $d)) {
            $dominio = $d['dominio_propio'] ? Str::lower(trim($d['dominio_propio'])) : null;
            if ($dominio !== $s->dominio_propio) {
                $cambios += ['dominio_propio' => $dominio, 'dominio_estado' => $dominio ? 'PENDIENTE' : null, 'dominio_token' => $dominio ? Str::lower(Str::random(32)) : null,
                    'dominio_verificado_en' => null];
            }
        }
        DB::table('sitio_web')->where('id', $s->id)->update($cambios + ['updated_at' => now()->format('Y-m-d H:i:s'), 'updated_by' => $u->id]);

        return $this->obtener();
    }

    public function subirPortada($archivo, User $u): object
    {
        $ruta = $archivo->storeAs('sitio', 'portada-'.Str::lower(Str::random(10)).'.'.$archivo->extension(), 'public');

        return $this->actualizar(['portada' => ['imagen_url' => $ruta]], $u);
    }

    /** "Verificar": el TXT `_stagecargo.{dominio}` tiene que tener el token. */
    public function verificar(): object
    {
        $s = $this->obtener();
        if (! $s->dominio_propio) {
            throw ValidationException::withMessages(['dominio_propio' => 'Primero indicá el dominio propio.']);
        }
        if (! in_array($s->dominio_token, $this->dns->txt("_stagecargo.{$s->dominio_propio}"), true)) {
            throw ValidationException::withMessages(['dominio_propio' => "Todavía no vemos el registro TXT _stagecargo.{$s->dominio_propio} con el token (el DNS puede tardar unas horas)."]);
        }
        $t = tenant();
        if ($t->domains()->where('domain', $s->dominio_propio)->doesntExist()) {
            if (Domain::where('domain', $s->dominio_propio)->exists()) {
                throw ValidationException::withMessages(['dominio_propio' => 'Ese dominio ya lo usa otra empresa de la plataforma.']);
            }
            $t->domains()->create(['domain' => $s->dominio_propio]);
        }
        $t->custom_domain = $s->dominio_propio;
        $t->save();
        DB::table('sitio_web')->where('id', $s->id)->update(['dominio_estado' => 'VERIFICADO', 'dominio_verificado_en' => now()->format('Y-m-d H:i:s')]);

        return $this->obtener();
    }

    public static function json(object $s): array
    {
        $portada = json_decode($s->portada, true) ?: [];
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return [
            'subdominio' => tenant()->domains()->orderBy('id')->value('domain') ?? tenant('id').'.'.$host,
            'dominio_propio' => $s->dominio_propio, 'dominio_estado' => $s->dominio_estado,
            /** Lo que hay que crear en el DNS del dominio propio. */
            'dominio_instrucciones' => $s->dominio_propio ? [
                ['tipo' => 'CNAME', 'nombre' => $s->dominio_propio, 'valor' => tenant('id').'.'.$host],
                ['tipo' => 'TXT', 'nombre' => "_stagecargo.{$s->dominio_propio}", 'valor' => $s->dominio_token],
            ] : [],
            'titulo' => $s->titulo, 'eslogan' => $s->eslogan, 'telefono' => $s->telefono, 'whatsapp' => $s->whatsapp, 'email_contacto' => $s->email_contacto,
            'direccion' => $s->direccion, 'redes' => json_decode($s->redes, true) ?: (object) [], 'seo' => json_decode($s->seo, true) ?: (object) [],
            'portada' => [...$portada, 'imagen_url' => isset($portada['imagen_url']) && $portada['imagen_url'] ? Storage::disk('public')->url($portada['imagen_url']) : null],
            'publicado' => (bool) $s->publicado,
        ];
    }
}
