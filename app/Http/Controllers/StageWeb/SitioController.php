<?php

namespace App\Http\Controllers\StageWeb;

use App\Http\Controllers\Controller;
use App\Models\Factura;
use App\Support\Calendario\Calendario;
use App\Support\Web\MensajesContacto;
use App\Support\Web\RastreoPublico;
use App\Support\Web\SitioPublico;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageWEB: la API pública del sitio de cada empresa (sin login, por su dominio).
 *
 * WEB-01 inicio, TRK-01 rastreo (también el unificado entre empresas), WEB-02 cotizador, WEB-03
 * servicios, WEB-04 sucursales, WEB-05 cuenta corporativa, WEB-06 contáctenos, WEB-07 preguntas,
 * WEB-08 páginas, WEB-09 consulta de factura y WEB-10 casillero en Miami. Con límite de pedidos por
 * minuto; los formularios llevan además un campo trampa (`sitio_web`, tiene que llegar vacío) contra
 * robots. Nunca expone teléfonos, CI ni direcciones de los envíos.
 */
#[Group('WEB Sitio público', weight: 1)]
class SitioController extends Controller
{
    public function __construct(private SitioPublico $sitio, private RastreoPublico $rastreo, private MensajesContacto $mensajes) {}

    /** WEB-01: marca, portada, banners vigentes, servicios destacados, cobertura, menú y pie. */
    public function inicio(): JsonResponse
    {
        return response()->json(['data' => $this->sitio->inicio()]);
    }

    /** TRK-01: hasta 10 números separados por coma (guía, pieza o, en casilleros, el tracking de la tienda). */
    #[QueryParameter('numeros', type: 'string', required: true, example: '12345,TES-00012345-1/2')]
    public function rastrear(Request $request): JsonResponse
    {
        $d = $request->validate(['numeros' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => $this->rastreo->buscar(explode(',', $d['numeros']))]);
    }

    /** TRK-01: el detalle de un envío. */
    public function rastreo(string $numero): JsonResponse
    {
        return response()->json(['data' => $this->rastreo->detalle($numero)
            ?? abort(response()->json(['message' => 'No encontramos ese envío. Revisá el número.', 'codigo' => 'NO_ENCONTRADO'], 404))]);
    }

    /** Rastreo unificado por el token de un envío entre dos empresas. */
    public function rastreoEncadenado(string $token): JsonResponse
    {
        return response()->json(['data' => $this->rastreo->encadenado($token) ?? abort(404)]);
    }

    /** WEB-02: el cotizador sin cuenta. */
    public function cotizar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'origen' => ['required', 'array'], 'origen.ciudad_id' => ['required', 'integer', Rule::exists('ciudad', 'id')->where('activo', true)],
            'destino' => ['required', 'array'], 'destino.ciudad_id' => ['required', 'integer', Rule::exists('ciudad', 'id')->where('activo', true)],
            'destino.lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:destino.lng'], 'destino.lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:destino.lat'],
            'piezas' => ['required', 'array', 'list', 'min:1', 'max:20'], 'piezas.*.tipo_embalaje' => ['nullable', 'string', Rule::exists('tipo_embalaje', 'codigo')],
            'piezas.*.peso_kg' => ['required', 'numeric', 'gt:0', 'max:99999'], 'piezas.*.largo_cm' => ['nullable', 'numeric', 'gt:0'],
            'piezas.*.ancho_cm' => ['nullable', 'numeric', 'gt:0'], 'piezas.*.alto_cm' => ['nullable', 'numeric', 'gt:0'], 'piezas.*.cantidad' => ['nullable', 'integer', 'min:1', 'max:20'],
            'seguro' => ['nullable', 'array'], 'seguro.categoria' => ['required_with:seguro', Rule::in(['ELECTRONICO', 'FRAGIL', 'GENERAL'])],
            'seguro.valor_asegurado' => ['required_with:seguro', 'numeric', 'min:0.01'],
        ]);

        return response()->json(['data' => $this->sitio->cotizar($d)]);
    }

    /** WEB-03: servicios con plazo y precio "desde". */
    public function servicios(): JsonResponse
    {
        return response()->json(['data' => $this->sitio->servicios()]);
    }

    /** WEB-03: detalle de un servicio (rutas con plazo y precio, seguro, preguntas). */
    public function servicio(string $codigo): JsonResponse
    {
        return response()->json(['data' => $this->sitio->servicio($codigo) ?? abort(404)]);
    }

    /** WEB-04: sucursales con el horario de hoy y si están abiertas ahora. */
    #[QueryParameter('q', type: 'string', description: 'Ciudad o zona.')]
    #[QueryParameter('abiertas', type: 'bool', description: 'Solo las abiertas ahora.')]
    public function sucursales(Request $request): JsonResponse
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:60'], 'abiertas' => ['nullable', 'boolean']]);

        return response()->json(['data' => $this->sitio->sucursales($f['q'] ?? null, $request->boolean('abiertas'))]);
    }

    /** WEB-07: preguntas frecuentes por categoría (con buscador). */
    #[QueryParameter('q', type: 'string')]
    public function preguntas(Request $request): JsonResponse
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $this->sitio->preguntas($f['q'] ?? null)]);
    }

    /** WEB-08: Nosotros, Términos, Privacidad, Artículos prohibidos, Cómo embalar u otra. */
    public function pagina(string $slug): JsonResponse
    {
        return response()->json(['data' => $this->sitio->pagina($slug) ?? abort(404)]);
    }

    /** WEB-06 Contáctenos: queda en la bandeja de mensajes con su número de seguimiento. */
    public function contacto(Request $request): JsonResponse
    {
        $d = $request->validate([
            'asunto' => ['required', Rule::in(['CONSULTA', 'COTIZACION_EMPRESA', 'RECLAMO', 'SUGERENCIA', 'TRABAJO', 'OTRO'])],
            'nombre' => ['required', 'string', 'max:150'], 'email' => ['required_without:celular', 'nullable', 'email', 'max:150'],
            'celular' => ['required_without:email', 'nullable', 'string', 'max:20'], 'ciudad' => ['nullable', 'string', 'max:80'],
            'guia_numero' => ['nullable', 'string', 'max:30'], 'mensaje' => ['required', 'string', 'max:1000'],
            'adjunto' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            /** Aceptación de la política de privacidad. */
            'acepta_privacidad' => ['accepted'],
            /** Campo trampa contra robots: tiene que llegar vacío. */
            'sitio_web' => ['nullable', 'max:0'],
        ], ['sitio_web.max' => 'No pudimos procesar el mensaje.']);
        $m = $this->mensajes->crear($d, $d['asunto'], $request->file('adjunto'), $request->ip());

        return response()->json(['data' => ['codigo' => $m->codigo, 'mensaje' => 'Recibimos tu mensaje. Te responderemos en menos de 24 horas.',
            /** Reclamo con guía: sugerir el reclamo formal desde la cuenta (CLI-16). */
            'sugerir_reclamo_formal' => $d['asunto'] === 'RECLAMO' && ! empty($d['guia_numero'])]], 201);
    }

    /** WEB-05 "Quiero una cuenta corporativa". */
    public function empresas(Request $request): JsonResponse
    {
        $d = $request->validate([
            'razon_social' => ['required', 'string', 'max:200'], 'nit' => ['required', 'string', 'max:20'], 'nombre' => ['required', 'string', 'max:150'],
            'cargo' => ['nullable', 'string', 'max:80'], 'email' => ['required', 'email', 'max:150'], 'celular' => ['required', 'string', 'max:20'],
            'ciudad' => ['required', 'string', 'max:80'], 'envios_mes' => ['nullable', Rule::in(['1-50', '51-200', '201-1000', '1000+'])],
            'mensaje' => ['nullable', 'string', 'max:1000'], 'sitio_web' => ['nullable', 'max:0'],
        ], ['sitio_web.max' => 'No pudimos procesar la solicitud.']);
        $m = $this->mensajes->crear($d + ['datos' => collect($d)->only(['razon_social', 'nit', 'cargo', 'envios_mes'])->all()], 'CUENTA_CORPORATIVA', null, $request->ip());

        return response()->json(['data' => ['codigo' => $m->codigo, 'mensaje' => 'Recibimos tu solicitud. Un asesor te contactará.']], 201);
    }

    /** WEB-09: la factura de un envío, con el NIT o carnet y el número de guía o de factura. */
    public function factura(Request $request): JsonResponse
    {
        $d = $request->validate(['documento' => ['required', 'string', 'max:20'], 'numero' => ['required', 'string', 'max:30'], 'sitio_web' => ['nullable', 'max:0']]);
        $porGuia = ctype_digit($d['numero']) ? DB::table('guia')->where('numero', (int) $d['numero'])->first(['id', 'estado']) : null;
        $f = DB::table('factura')->where('nit_ci', $d['documento'])
            ->where(fn ($q) => $q->where('erp_numero', $d['numero'])
                ->when($porGuia, fn ($w) => $w->orWhereIn('id', DB::table('factura_guia')->where('guia_id', $porGuia->id)->select('factura_id'))))
            ->orderByDesc('id')->first();
        if (! $f) {
            if ($porGuia && DB::table('guia')->where('id', $porGuia->id)->whereRaw("coalesce(destinatario->>'documento', '') = ? or exists (select 1 from cliente c where c.id = guia.cliente_id and (c.nit = ? or c.nro_documento = ?))",
                [$d['documento'], $d['documento'], $d['documento']])->exists()) {
                return response()->json(['data' => ['estado' => 'SIN_FACTURA', 'mensaje' => 'Tu factura se emitirá al confirmar el pago.']]);
            }
            throw ValidationException::withMessages(['numero' => 'No encontramos una factura con esos datos.']);
        }

        return response()->json(['data' => [
            'estado' => $f->estado, 'numero' => $f->erp_numero, 'fecha' => Calendario::localONull($f->emitida_en, 'Y-m-d'),
            'razon_social' => $f->razon_social, 'importe' => (float) $f->importe_total, 'pdf_url' => (new Factura)->forceFill((array) $f)->urlDocumento(), 'cuf' => $f->erp_cuf,
            'anulada' => $f->estado === 'ANULADA',
        ]]);
    }

    /** WEB-10: el casillero en Miami (404 si la empresa no es de casillero). */
    public function casillero(): JsonResponse
    {
        return response()->json(['data' => $this->sitio->casillero() ?? abort(404)]);
    }

    /** WEB-10: calculadora del casillero (precio en USD y Bs). */
    public function cotizarCasillero(Request $request): JsonResponse
    {
        abort_unless($this->sitio->casillero(), 404);
        $d = $request->validate(['peso_kg' => ['required', 'numeric', 'min:0.01', 'max:1000'], 'largo_cm' => ['nullable', 'numeric', 'min:0'],
            'ancho_cm' => ['nullable', 'numeric', 'min:0'], 'alto_cm' => ['nullable', 'numeric', 'min:0']]);

        return response()->json(['data' => $this->sitio->cotizarCasillero($d)]);
    }
}
