<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Web\SitioWeb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-22 Sitio web (StageWEB sin programador).
 *
 * Marca y dominio: subdominio de la plataforma y dominio propio con sus instrucciones de DNS y su
 * verificación. Portada: título, subtítulo, imagen, accesos rápidos visibles y orden de las secciones
 * del inicio. Banners (vigencia, orden), páginas de contenido (Markdown, en menú, en pie, publicadas),
 * preguntas frecuentes por categoría, contacto y redes. El logo y los colores son los de ADM-25.
 */
#[Group('ADM-22 Sitio web', weight: 22)]
class SitioWebController extends Controller
{
    public function __construct(private SitioWeb $sitio) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => SitioWeb::json($this->sitio->obtener())]);
    }

    public function update(Request $request): JsonResponse
    {
        $d = $request->validate([
            'titulo' => ['sometimes', 'string', 'max:120'], 'eslogan' => ['sometimes', 'nullable', 'string', 'max:200'],
            'telefono' => ['sometimes', 'nullable', 'string', 'max:20'], 'whatsapp' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email_contacto' => ['sometimes', 'nullable', 'email', 'max:150'], 'direccion' => ['sometimes', 'nullable', 'string', 'max:255'],
            'redes' => ['sometimes', 'array'], 'redes.*' => ['nullable', 'url', 'max:255'],
            'seo' => ['sometimes', 'array'], 'seo.descripcion' => ['nullable', 'string', 'max:300'], 'seo.palabras' => ['nullable', 'string', 'max:300'],
            'portada' => ['sometimes', 'array'], 'portada.titulo' => ['nullable', 'string', 'max:120'], 'portada.subtitulo' => ['nullable', 'string', 'max:250'],
            /** Accesos rápidos visibles: enviar, cotizar, recojo, sucursal. */
            'portada.accesos' => ['nullable', 'array'], 'portada.accesos.*' => [Rule::in(SitioWeb::ACCESOS)],
            /** Orden de las secciones del inicio. */
            'portada.secciones' => ['nullable', 'array'], 'portada.secciones.*' => [Rule::in(SitioWeb::SECCIONES)],
            /** Sin `www.`… o con, como la empresa lo use; vuelve a quedar Pendiente al cambiarlo. */
            'dominio_propio' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/i'],
            'publicado' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => SitioWeb::json($this->sitio->actualizar($d, $request->user()))]);
    }

    /** Imagen de fondo de la portada (multipart `imagen`). */
    public function portada(Request $request): JsonResponse
    {
        $request->validate(['imagen' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096']]);

        return response()->json(['data' => SitioWeb::json($this->sitio->subirPortada($request->file('imagen'), $request->user()))]);
    }

    /** "Verificar" el dominio propio (registro TXT con el token). */
    public function verificarDominio(): JsonResponse
    {
        return response()->json(['data' => SitioWeb::json($this->sitio->verificar())]);
    }

    // ── Banners ──────────────────────────────────────────────────────────────────────────────────

    public function banners(): JsonResponse
    {
        return response()->json(['data' => DB::table('banner_web')->orderBy('orden')->orderBy('id')->get()->map(fn ($b) => $this->bannerJson($b))]);
    }

    /** Nuevo banner (multipart con `imagen`). */
    public function crearBanner(Request $request): JsonResponse
    {
        $d = $request->validate(['imagen' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096'], ...$this->reglasBanner(true)]);
        $id = DB::table('banner_web')->insertGetId(collect($d)->except('imagen')->all() + ['vigente_desde' => $d['vigente_desde'] ?? now()->setTimezone('America/La_Paz')->toDateString(),
            'imagen_url' => $request->file('imagen')->storeAs('sitio', 'banner-'.Str::lower(Str::random(10)).'.'.$request->file('imagen')->extension(), 'public'),
            'orden' => (int) DB::table('banner_web')->max('orden') + 1]);

        return response()->json(['data' => $this->bannerJson(DB::table('banner_web')->find($id))], 201);
    }

    public function editarBanner(Request $request, int $banner): JsonResponse
    {
        DB::table('banner_web')->where('id', $banner)->firstOrFail();
        DB::table('banner_web')->where('id', $banner)->update($request->validate($this->reglasBanner(false)));

        return response()->json(['data' => $this->bannerJson(DB::table('banner_web')->find($banner))]);
    }

    public function borrarBanner(int $banner): JsonResponse
    {
        DB::table('banner_web')->where('id', $banner)->delete();

        return response()->json(['data' => ['id' => $banner]]);
    }

    // ── Páginas ──────────────────────────────────────────────────────────────────────────────────

    public function paginas(): JsonResponse
    {
        return response()->json(['data' => DB::table('pagina_web')->orderBy('orden')->orderBy('id')->get()->map(fn ($p) => $this->paginaJson($p))]);
    }

    public function crearPagina(Request $request): JsonResponse
    {
        $d = $request->validate($this->reglasPagina(true));
        $id = DB::table('pagina_web')->insertGetId($d + ['updated_at' => now()->format('Y-m-d H:i:s'), 'updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->paginaJson(DB::table('pagina_web')->find($id))], 201);
    }

    public function editarPagina(Request $request, int $pagina): JsonResponse
    {
        DB::table('pagina_web')->where('id', $pagina)->firstOrFail();
        DB::table('pagina_web')->where('id', $pagina)->update($request->validate($this->reglasPagina(false, $pagina)) + ['updated_at' => now()->format('Y-m-d H:i:s'),
            'updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->paginaJson(DB::table('pagina_web')->find($pagina))]);
    }

    public function borrarPagina(int $pagina): JsonResponse
    {
        DB::table('pagina_web')->where('id', $pagina)->delete();

        return response()->json(['data' => ['id' => $pagina]]);
    }

    // ── Preguntas frecuentes ─────────────────────────────────────────────────────────────────────

    public function preguntas(): JsonResponse
    {
        return response()->json(['data' => DB::table('pregunta_frecuente')->orderBy('categoria')->orderBy('orden')->orderBy('id')->get()]);
    }

    public function crearPregunta(Request $request): JsonResponse
    {
        $d = $request->validate($this->reglasPregunta(true));
        $id = DB::table('pregunta_frecuente')->insertGetId($d + ['orden' => (int) DB::table('pregunta_frecuente')->where('categoria', $d['categoria'])->max('orden') + 1]);

        return response()->json(['data' => DB::table('pregunta_frecuente')->find($id)], 201);
    }

    public function editarPregunta(Request $request, int $pregunta): JsonResponse
    {
        DB::table('pregunta_frecuente')->where('id', $pregunta)->firstOrFail();
        DB::table('pregunta_frecuente')->where('id', $pregunta)->update($request->validate($this->reglasPregunta(false)));

        return response()->json(['data' => DB::table('pregunta_frecuente')->find($pregunta)]);
    }

    public function borrarPregunta(int $pregunta): JsonResponse
    {
        DB::table('pregunta_frecuente')->where('id', $pregunta)->delete();

        return response()->json(['data' => ['id' => $pregunta]]);
    }

    /** Reordenar (arrastrar): `tipo` banners, paginas o preguntas y los ids en el orden nuevo. */
    public function ordenar(Request $request, string $tipo): JsonResponse
    {
        $tabla = ['banners' => 'banner_web', 'paginas' => 'pagina_web', 'preguntas' => 'pregunta_frecuente'][$tipo] ?? abort(404);
        $d = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']]);
        foreach (array_values($d['ids']) as $i => $id) {
            DB::table($tabla)->where('id', $id)->update(['orden' => $i + 1]);
        }

        return response()->json(['data' => DB::table($tabla)->orderBy('orden')->pluck('id')]);
    }

    private function bannerJson(object $b): array
    {
        $hoy = now()->setTimezone('America/La_Paz')->toDateString();

        return [...(array) $b, 'imagen_url' => Storage::disk('public')->url($b->imagen_url), 'activo' => (bool) $b->activo,
            'vigente_desde' => substr((string) $b->vigente_desde, 0, 10), 'vigente_hasta' => $b->vigente_hasta ? substr((string) $b->vigente_hasta, 0, 10) : null,
            /** Activo y dentro de su vigencia hoy: se muestra en el inicio. */
            'visible' => (bool) $b->activo && substr((string) $b->vigente_desde, 0, 10) <= $hoy && (! $b->vigente_hasta || substr((string) $b->vigente_hasta, 0, 10) >= $hoy)];
    }

    private function paginaJson(object $p): array
    {
        return [...(array) $p, 'en_menu' => (bool) $p->en_menu, 'en_pie' => (bool) $p->en_pie, 'publicada' => (bool) $p->publicada,
            'updated_at' => $p->updated_at ? str_replace(' ', 'T', substr((string) $p->updated_at, 0, 19)).'Z' : null];
    }

    private function reglasBanner(bool $crear): array
    {
        $r = $crear ? 'required' : 'sometimes';

        return ['titulo' => [$r, 'string', 'max:120'], 'texto' => ['sometimes', 'nullable', 'string', 'max:250'], 'boton_texto' => ['sometimes', 'nullable', 'string', 'max:40'],
            'boton_enlace' => ['sometimes', 'nullable', 'string', 'max:255'], 'vigente_desde' => ['sometimes', 'date'],
            'vigente_hasta' => ['sometimes', 'nullable', 'date', 'after_or_equal:vigente_desde'], 'activo' => ['sometimes', 'boolean']];
    }

    private function reglasPagina(bool $crear, ?int $id = null): array
    {
        $r = $crear ? 'required' : 'sometimes';

        return ['slug' => [$r, 'string', 'max:60', 'regex:/^[a-z0-9-]+$/', Rule::unique('pagina_web', 'slug')->ignore($id)],
            'tipo' => ['sometimes', Rule::in(['NOSOTROS', 'TERMINOS', 'PRIVACIDAD', 'PROHIBIDOS', 'EMBALAJE', 'OTRA'])],
            'titulo' => [$r, 'string', 'max:120'], 'contenido' => [$r, 'string', 'max:100000'],
            'en_menu' => ['sometimes', 'boolean'], 'en_pie' => ['sometimes', 'boolean'], 'publicada' => ['sometimes', 'boolean']];
    }

    private function reglasPregunta(bool $crear): array
    {
        $r = $crear ? 'required' : 'sometimes';

        return ['categoria' => [$r, 'string', 'max:40'], 'pregunta' => [$r, 'string', 'max:250'], 'respuesta' => [$r, 'string', 'max:5000'], 'activa' => ['sometimes', 'boolean']];
    }
}
