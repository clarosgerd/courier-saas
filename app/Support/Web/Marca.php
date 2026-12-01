<?php

namespace App\Support\Web;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-25 Identidad de marca (modelo v14: tabla `marca`, aquí con versiones).
 *
 * Una sola fuente para StageWEB, StageCLI, WhatsApp, la consola, la app del mensajero, la guía
 * impresa, el sticker y los correos. Se edita en un borrador ("Guardar borrador"), se aplica en
 * todas las aplicaciones con "Publicar marca" y "Restaurar marca anterior" vuelve a publicar una
 * versión vieja; queda el historial con quién y cuándo. Cada color trae su contraste sobre blanco
 * (WCAG) y, si no se lee bien en textos, el tono más oscuro sugerido ("Poco legible: para textos
 * usaremos #8A6E00"). Los colores de estado (entregado, fallido…) no se personalizan. Al publicar se
 * sincronizan el logo y el color primario que ya usan StageWeb y StageBACK (`branding_config`).
 */
class Marca
{
    public const TIPOGRAFIAS = ['INTER', 'ROBOTO', 'POPPINS', 'MONTSERRAT', 'OPEN_SANS', 'LATO', 'NUNITO', 'SOURCE_SANS'];

    public const BORDES = ['RECTO', 'SUAVE', 'REDONDEADO'];

    /** Archivos de la marca: campo de los datos y reglas (SVG no: puede llevar scripts). */
    public const ARCHIVOS = [
        'logo_horizontal' => ['campo' => 'logo_horizontal_url', 'reglas' => ['required', 'image', 'mimes:png,webp', 'max:2048', 'dimensions:max_width=4000,max_height=2000']],
        'isotipo' => ['campo' => 'isotipo_url', 'reglas' => ['required', 'image', 'mimes:png,webp', 'max:2048', 'dimensions:min_width=512,min_height=512,ratio=1']],
        'logo_monocromo' => ['campo' => 'logo_monocromo_url', 'reglas' => ['required', 'image', 'mimes:png,webp', 'max:2048']],
        'fondo_ingreso' => ['campo' => 'fondo_ingreso_url', 'reglas' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096']],
    ];

    public static function reglas(): array
    {
        $hex = ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'];

        return [
            'nombre_comercial' => ['sometimes', 'string', 'max:80'], 'eslogan' => ['sometimes', 'nullable', 'string', 'max:160'],
            'anio_fundacion' => ['sometimes', 'nullable', 'integer', 'between:1900,2100'], 'historia' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'color_primario' => ['sometimes', 'regex:/^#[0-9A-Fa-f]{6}$/'], 'color_secundario' => ['sometimes', ...$hex],
            'color_acento' => ['sometimes', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'tipografia' => ['sometimes', 'in:'.implode(',', self::TIPOGRAFIAS)], 'estilo_bordes' => ['sometimes', 'in:'.implode(',', self::BORDES)],
        ];
    }

    /** La marca vigente (la publicada o, si nunca se publicó, la de partida). */
    public function publicada(): array
    {
        $v = DB::table('marca_version')->where('estado', 'PUBLICADA')->orderByDesc('id')->first();

        return $v ? json_decode($v->datos, true) : $this->inicial();
    }

    public function borrador(): ?array
    {
        $v = DB::table('marca_version')->where('estado', 'BORRADOR')->orderByDesc('id')->first();

        return $v ? json_decode($v->datos, true) : null;
    }

    /** "Guardar borrador": cambia solo lo que viene (sobre el borrador o, si no hay, sobre la publicada). */
    public function guardar(array $cambios, User $u): array
    {
        foreach (['color_primario', 'color_secundario', 'color_acento'] as $c) {
            if (! empty($cambios[$c])) {
                $cambios[$c] = strtoupper($cambios[$c]);
            }
        }
        $datos = array_merge($this->borrador() ?? $this->publicada(), $cambios);
        $id = DB::table('marca_version')->where('estado', 'BORRADOR')->value('id');
        $id ? DB::table('marca_version')->where('id', $id)->update(['datos' => json_encode($datos)])
            : DB::table('marca_version')->insert(['estado' => 'BORRADOR', 'datos' => json_encode($datos), 'created_by' => $u->id, 'created_at' => now()->format('Y-m-d H:i:s')]);

        return $datos;
    }

    /** Sube un logo o el fondo del ingreso al borrador. */
    public function subir(string $tipo, UploadedFile $archivo, User $u): array
    {
        $ruta = $archivo->storeAs('branding', $tipo.'-'.Str::lower(Str::random(10)).'.'.$archivo->extension(), 'public');

        return $this->guardar([self::ARCHIVOS[$tipo]['campo'] => $ruta], $u);
    }

    /** "Publicar marca": el borrador pasa a ser la marca de todas las aplicaciones. */
    public function publicar(User $u): array
    {
        $b = DB::table('marca_version')->where('estado', 'BORRADOR')->orderByDesc('id')->first()
            ?? throw ValidationException::withMessages(['marca' => 'No hay cambios en borrador para publicar.']);
        $datos = json_decode($b->datos, true);
        if (empty($datos['nombre_comercial']) || empty($datos['color_primario']) || empty($datos['color_acento'])) {
            throw ValidationException::withMessages(['marca' => 'Faltan el nombre comercial y los colores primario y de acento.']);
        }
        DB::transaction(function () use ($b, $u) {
            DB::table('marca_version')->where('estado', 'PUBLICADA')->update(['estado' => 'ARCHIVADA']);
            DB::table('marca_version')->where('id', $b->id)->update(['estado' => 'PUBLICADA', 'publicada_en' => now()->format('Y-m-d H:i:s'), 'publicada_por' => $u->id]);
        });
        $this->sincronizar($datos);

        return $datos;
    }

    /** "Restaurar marca anterior": vuelve a publicar una versión del historial (por defecto, la anterior). */
    public function restaurar(?int $versionId, User $u): array
    {
        $v = DB::table('marca_version')->where('estado', 'ARCHIVADA')->when($versionId, fn ($q) => $q->where('id', $versionId))->orderByDesc('publicada_en')->orderByDesc('id')->first()
            ?? throw ValidationException::withMessages(['version_id' => 'No hay una marca anterior para restaurar.']);
        $datos = json_decode($v->datos, true);
        DB::transaction(function () use ($datos, $u) {
            DB::table('marca_version')->where('estado', 'PUBLICADA')->update(['estado' => 'ARCHIVADA']);
            DB::table('marca_version')->insert(['estado' => 'PUBLICADA', 'datos' => json_encode($datos), 'created_by' => $u->id, 'created_at' => now()->format('Y-m-d H:i:s'),
                'publicada_en' => now()->format('Y-m-d H:i:s'), 'publicada_por' => $u->id]);
        });
        $this->sincronizar($datos);

        return $datos;
    }

    public function historial(): array
    {
        return DB::table('marca_version')->leftJoin('users', 'users.id', '=', 'marca_version.publicada_por')->whereIn('marca_version.estado', ['PUBLICADA', 'ARCHIVADA'])
            ->orderByDesc('marca_version.publicada_en')->orderByDesc('marca_version.id')->limit(50)
            ->get(['marca_version.id', 'marca_version.estado', 'marca_version.publicada_en', 'users.name as publicada_por'])
            ->map(fn ($v) => ['id' => $v->id, 'vigente' => $v->estado === 'PUBLICADA', 'publicada_por' => $v->publicada_por,
                'publicada_en' => $v->publicada_en ? str_replace(' ', 'T', substr((string) $v->publicada_en, 0, 19)).'Z' : null])->values()->all();
    }

    /** Los datos para las apps: URLs de los archivos, favicon (del isotipo) y la evaluación de cada color. */
    public static function json(array $d): array
    {
        $url = fn (?string $ruta) => $ruta ? Storage::disk('public')->url($ruta) : null;

        return [
            'nombre_comercial' => $d['nombre_comercial'] ?? null, 'eslogan' => $d['eslogan'] ?? null, 'anio_fundacion' => $d['anio_fundacion'] ?? null,
            'historia' => $d['historia'] ?? null,
            'logo_horizontal_url' => $url($d['logo_horizontal_url'] ?? null), 'isotipo_url' => $url($d['isotipo_url'] ?? null),
            'logo_monocromo_url' => $url($d['logo_monocromo_url'] ?? null), 'favicon_url' => $url($d['isotipo_url'] ?? null),
            'fondo_ingreso_url' => $url($d['fondo_ingreso_url'] ?? null),
            'colores' => collect(['primario' => $d['color_primario'] ?? null, 'secundario' => $d['color_secundario'] ?? null, 'acento' => $d['color_acento'] ?? null])
                ->map(fn ($c) => $c ? self::evaluar($c) : null)->all(),
            'tipografia' => $d['tipografia'] ?? 'INTER', 'estilo_bordes' => $d['estilo_bordes'] ?? 'SUAVE',
        ];
    }

    /** Contraste sobre blanco y, si no llega a 4,5 (WCAG AA), el tono más oscuro que sí se lee. */
    public static function evaluar(string $hex): array
    {
        $hex = strtoupper($hex);
        $contraste = self::contraste($hex);

        return ['hex' => $hex, 'contraste' => $contraste, 'legible' => $contraste >= 4.5, 'para_textos' => $contraste >= 4.5 ? $hex : self::accesible($hex)];
    }

    public static function contraste(string $color, string $fondo = '#FFFFFF'): float
    {
        [$a, $b] = [self::luminancia($color), self::luminancia($fondo)];

        return round((max($a, $b) + 0.05) / (min($a, $b) + 0.05), 2);
    }

    /** Oscurece el color (5 % por paso) hasta que se lea sobre el fondo, como `fn_color_accesible`. */
    public static function accesible(string $color, string $fondo = '#FFFFFF'): string
    {
        [$r, $g, $b] = self::rgb($color);
        $hex = strtoupper($color);
        for ($i = 0; self::contraste($hex, $fondo) < 4.5 && $i < 60; $i++) {
            [$r, $g, $b] = [$r * 0.95, $g * 0.95, $b * 0.95];
            $hex = sprintf('#%02X%02X%02X', (int) round($r), (int) round($g), (int) round($b));
        }

        return $hex;
    }

    private static function luminancia(string $hex): float
    {
        $c = array_map(fn ($v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, self::rgb($hex));

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    private static function rgb(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    /** La de partida: el nombre de la empresa y lo que ya tenía en ADM-02 (logo y color primario). */
    private function inicial(): array
    {
        $b = tenant('branding_config') ?? [];

        return ['nombre_comercial' => (string) tenant('name'), 'eslogan' => null, 'anio_fundacion' => null, 'historia' => null,
            'logo_horizontal_url' => $b['logo_path'] ?? null, 'isotipo_url' => null, 'logo_monocromo_url' => null, 'fondo_ingreso_url' => null,
            'color_primario' => $b['color_primario'] ?? '#0F4C81', 'color_secundario' => null, 'color_acento' => '#F28C28', 'tipografia' => 'INTER', 'estilo_bordes' => 'SUAVE'];
    }

    /** StageWeb, StageBACK y ADM-02 leen el logo y el color primario de `branding_config`. */
    private function sincronizar(array $d): void
    {
        $t = tenant();
        $t->branding_config = [...($t->branding_config ?? []), 'color_primario' => $d['color_primario'] ?? null, 'logo_path' => $d['logo_horizontal_url'] ?? null,
            'marca' => collect($d)->only(['nombre_comercial', 'eslogan', 'isotipo_url', 'logo_monocromo_url', 'color_secundario', 'color_acento', 'tipografia', 'estilo_bordes'])->all()];
        $t->save();
    }
}
