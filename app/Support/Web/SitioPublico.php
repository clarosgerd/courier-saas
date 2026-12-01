<?php

namespace App\Support\Web;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Servicio;
use App\Models\TipoEmbalaje;
use App\Support\Box\CotizadorBox;
use App\Support\Envios\ReglasTransporte;
use App\Support\ParametrosEmpresa;
use App\Support\Tarifas\CotizadorEnvio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * StageWEB: lo que muestra el sitio público de la empresa (WEB-01 a WEB-10), todo de solo lectura y
 * sin datos internos. La marca es la publicada (ADM-25); el contenido, el de ADM-22.
 */
class SitioPublico
{
    public function __construct(private Marca $marca, private SitioWeb $sitio, private CotizadorEnvio $cotizador) {}

    /** WEB-01: marca, portada, contacto, banners vigentes, servicios, cobertura, menú y pie. */
    public function inicio(): array
    {
        $s = SitioWeb::json($this->sitio->obtener());
        $hoy = now()->setTimezone('America/La_Paz')->toDateString();
        $sucursales = Branch::where('activa', true)->where('tipo', '<>', 'WAREHOUSE')->get(['id', 'ciudad_id', 'es_hub_transito', 'tipo']);

        return [
            'marca' => Marca::json($this->marca->publicada()),
            'sitio' => collect($s)->only(['titulo', 'eslogan', 'telefono', 'whatsapp', 'email_contacto', 'direccion', 'redes', 'seo', 'portada', 'publicado'])->all(),
            'banners' => DB::table('banner_web')->where('activo', true)->where('vigente_desde', '<=', $hoy)
                ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $hoy))->orderBy('orden')->get()
                ->map(fn ($b) => ['titulo' => $b->titulo, 'texto' => $b->texto, 'imagen_url' => Storage::disk('public')->url($b->imagen_url),
                    'boton_texto' => $b->boton_texto, 'boton_enlace' => $b->boton_enlace])->values(),
            'servicios' => array_slice($this->servicios(), 0, 4),
            'cobertura' => [
                'sucursales' => $sucursales->count(), 'ciudades' => $sucursales->pluck('ciudad_id')->filter()->unique()->count(),
                'hubs' => $sucursales->where('es_hub_transito', true)->count(),
                'mapa' => Ciudad::whereIn('id', $sucursales->pluck('ciudad_id')->filter()->unique())->orderBy('nombre')
                    ->get(['codigo', 'nombre', DB::raw('ST_Y(centro::geometry) as lat'), DB::raw('ST_X(centro::geometry) as lng')])
                    ->map(fn ($c) => ['codigo' => $c->codigo, 'nombre' => $c->nombre, 'lat' => $c->lat !== null ? (float) $c->lat : null, 'lng' => $c->lng !== null ? (float) $c->lng : null]),
            ],
            'menu' => $this->paginasEn('en_menu'), 'pie' => $this->paginasEn('en_pie'),
            /** Empresa de casillero (tiene warehouse): mostrar "Casillero en Miami" (WEB-10). */
            'casillero' => $this->tieneCasillero(),
        ];
    }

    /** WEB-03: servicios visibles con plazo y precio "desde". */
    public function servicios(): array
    {
        return Servicio::where('activo', true)->where('visible_cliente', true)->where('requiere_habilitacion', false)->orderBy('nombre')->get()
            ->map(fn (Servicio $s) => $this->servicioJson($s))->values()->all();
    }

    public function servicio(string $codigo): ?array
    {
        $s = Servicio::where('activo', true)->where('visible_cliente', true)->whereRaw('upper(codigo) = upper(?)', [$codigo])->first();
        if (! $s) {
            return null;
        }
        $ciudades = Ciudad::pluck('nombre', 'id');

        return $this->servicioJson($s) + [
            'admite_seguro' => (bool) $s->admite_seguro, 'peso_max_pieza_kg' => $s->peso_max_pieza_kg !== null ? (float) $s->peso_max_pieza_kg : null,
            /** Plazo y precio base por ruta. */
            'rutas' => DB::table('tarifa_rango')->join('tarifario', 'tarifario.id', '=', 'tarifa_rango.tarifario_id')->where('tarifario.servicio_id', $s->id)
                ->whereNotNull('tarifa_rango.ciudad_origen_id')->select('tarifa_rango.ciudad_origen_id', 'tarifa_rango.ciudad_destino_id', DB::raw('min(tarifa_rango.importe_base) as desde'))
                ->groupBy('tarifa_rango.ciudad_origen_id', 'tarifa_rango.ciudad_destino_id')->limit(100)->get()
                ->map(fn ($r) => ['origen' => $ciudades[$r->ciudad_origen_id] ?? null, 'destino' => $ciudades[$r->ciudad_destino_id] ?? null, 'desde' => (float) $r->desde,
                    'horas' => $s->horas_compromiso])->values(),
            'preguntas' => DB::table('pregunta_frecuente')->where('activa', true)->whereRaw('lower(categoria) = lower(?)', [$s->nombre])->orderBy('orden')->get(['pregunta', 'respuesta']),
        ];
    }

    /** WEB-04: sucursales de atención con horario de hoy y "abierta ahora". */
    public function sucursales(?string $ciudad, bool $soloAbiertas): array
    {
        $ahora = now()->setTimezone('America/La_Paz');
        $dia = $ahora->dayOfWeekIso;
        $hora = $ahora->format('H:i');

        return Branch::with(['horarios' => fn ($q) => $q->orderBy('hora_desde')])->select('branches.*')
            ->selectRaw('ST_Y(location::geometry) as lat, ST_X(location::geometry) as lng')
            ->where('activa', true)->whereIn('tipo', ['OFICINA', 'AGENCIA', 'HUB'])
            ->when($ciudad, fn ($q, $c) => $q->where(fn ($w) => $w->whereIn('ciudad_id', Ciudad::where('codigo', strtoupper($c))->orWhere('nombre', 'ilike', "%{$c}%")->select('id'))
                ->orWhere('address', 'ilike', "%{$c}%")))
            ->orderBy('name')->get()
            ->map(function (Branch $b) use ($dia, $hora) {
                $hoy = $b->horarios->where('dia_semana', $dia)->values();
                $abierta = $hoy->first(fn ($h) => substr((string) $h->hora_desde, 0, 5) <= $hora && substr((string) $h->hora_hasta, 0, 5) > $hora);

                return [
                    'id' => $b->id, 'nombre' => $b->name, 'direccion' => $b->address, 'telefono' => $b->telefono, 'ciudad' => Ciudad::whereKey($b->ciudad_id)->value('nombre'),
                    'lat' => $b->lat !== null ? (float) $b->lat : null, 'lng' => $b->lng !== null ? (float) $b->lng : null,
                    'horario_hoy' => $hoy->map(fn ($h) => substr((string) $h->hora_desde, 0, 5).'–'.substr((string) $h->hora_hasta, 0, 5))->values(),
                    /** "Abierto hasta las 19:00" o "Cerrado". */
                    'abierta_ahora' => (bool) $abierta, 'abierta_hasta' => $abierta ? substr((string) $abierta->hora_hasta, 0, 5) : null,
                    'servicios' => ['envio', 'retiro', 'pago'],
                ];
            })->when($soloAbiertas, fn ($c) => $c->where('abierta_ahora', true))->values()->all();
    }

    /** WEB-07: preguntas activas por categoría (con buscador). */
    public function preguntas(?string $q): array
    {
        return DB::table('pregunta_frecuente')->where('activa', true)
            ->when($q, fn ($w, $t) => $w->where(fn ($x) => $x->where('pregunta', 'ilike', "%{$t}%")->orWhere('respuesta', 'ilike', "%{$t}%")))
            ->orderBy('categoria')->orderBy('orden')->get(['categoria', 'pregunta', 'respuesta'])
            ->groupBy('categoria')->map(fn ($g, $cat) => ['categoria' => $cat, 'preguntas' => $g->map(fn ($p) => ['pregunta' => $p->pregunta, 'respuesta' => $p->respuesta])->values()])
            ->values()->all();
    }

    /** WEB-08: una página publicada (Markdown); "Nosotros" suma la historia de la marca. */
    public function pagina(string $slug): ?array
    {
        $p = DB::table('pagina_web')->where('slug', $slug)->where('publicada', true)->first();
        if (! $p) {
            return null;
        }

        return ['slug' => $p->slug, 'tipo' => $p->tipo, 'titulo' => $p->titulo, 'contenido' => $p->contenido,
            'actualizada' => $p->updated_at ? substr((string) $p->updated_at, 0, 10) : null,
            'historia' => $p->tipo === 'NOSOTROS' ? ($this->marca->publicada()['historia'] ?? null) : null,
            /** Artículos prohibidos: los del catálogo (para la grilla de íconos). */
            'articulos' => $p->tipo === 'PROHIBIDOS' ? ReglasTransporte::catalogo()['articulos_restringidos'] : null];
    }

    /** WEB-02: el cotizador de CLI-04 sin cuenta: origen y destino por ciudad (o punto), piezas y seguro. */
    public function cotizar(array $d): array
    {
        $embalajes = TipoEmbalaje::all()->keyBy('codigo');
        $piezas = [];
        foreach ($d['piezas'] as $i => $p) {
            $t = $embalajes[$p['tipo_embalaje'] ?? ''] ?? null;
            if ($t && ! $t->requiere_dimensiones) {
                $p['largo_cm'] = $p['ancho_cm'] = $p['alto_cm'] = null;
            }
            if ($t?->peso_maximo_kg !== null && (float) $p['peso_kg'] > (float) $t->peso_maximo_kg) {
                throw ValidationException::withMessages(["piezas.{$i}.peso_kg" => 'Un '.mb_strtolower($t->descripcion).' admite hasta '.(float) $t->peso_maximo_kg.' kg.']);
            }
            $n = (int) ($p['cantidad'] ?? 1);
            unset($p['cantidad']);
            array_push($piezas, ...array_fill(0, $n, $p));
        }
        $punto = isset($d['destino']['lat'], $d['destino']['lng']) ? sprintf('SRID=4326;POINT(%F %F)', (float) $d['destino']['lng'], (float) $d['destino']['lat']) : null;

        return collect($this->servicios())->map(function ($sj) use ($d, $piezas, $punto) {
            $s = Servicio::find($sj['id']);
            $c = $this->cotizador->cotizar(['cliente' => null, 'servicio' => $s, 'ciudad_origen_id' => $d['origen']['ciudad_id'], 'ciudad_destino_id' => $d['destino']['ciudad_id'],
                'punto_entrega' => $punto, 'piezas' => $piezas, 'modalidad_pago' => 'PREPAGO', 'seguro' => $s->admite_seguro ? ($d['seguro'] ?? null) : null]);
            $motivo = $c['excede_peso'] ? 'EXCEDE_PESO' : ($c['tiene_tarifa'] ? null : 'SIN_TARIFA');

            return ['servicio' => collect($sj)->only(['id', 'codigo', 'nombre', 'horas_compromiso'])->all(), 'disponible' => $motivo === null, 'motivo' => $motivo,
                'aviso' => $motivo === 'EXCEDE_PESO' ? $c['excede_peso'] : null, 'total' => $motivo === null ? $c['total'] : null,
                'peso_tarifable_kg' => $c['peso_tarifable_kg'], 'fecha_estimada' => $this->fechaEstimada($s)];
        })->sortBy(fn ($t) => [$t['disponible'] ? 0 : 1, $t['total'] ?? PHP_INT_MAX])->values()->all();
    }

    /** WEB-10: el casillero en Miami (solo empresas de casillero). */
    public function casillero(): ?array
    {
        if (! $this->tieneCasillero()) {
            return null;
        }
        $t = CotizadorBox::tarifaPorDefecto();

        return [
            'pasos' => ['Abre tu casillero', 'Compra con tu dirección en Miami', 'Pre-alerta tu compra', 'Recíbelo en tu ciudad'],
            'tarifa' => $t ? ['usd_kg' => (float) $t->usd_kg, 'minimo_kg' => (float) $t->minimo_kg, 'cobrable' => $t->cobrable, 'factor_volumetrico' => (float) $t->factor_volumetrico] : null,
            'tipo_cambio' => CotizadorBox::tipoCambio(),
            'nota_volumetrico' => 'Se cobra el mayor entre el peso real y el volumétrico (largo × ancho × alto / factor).',
            /** Qué no se puede traer: categorías no aceptadas o que no van por avión, y artículos prohibidos. */
            'no_se_puede' => collect(ReglasTransporte::catalogo()['categorias'])->filter(fn ($c) => ! $c['aceptada'] || ! $c['admite_aereo'])
                ->map(fn ($c) => ['categoria' => $c['codigo'], 'descripcion' => $c['descripcion'], 'motivo' => ! $c['aceptada'] ? 'No se acepta' : 'No viaja por avión'])->values(),
            'prohibidos' => ReglasTransporte::catalogo()['articulos_restringidos'],
        ];
    }

    public function cotizarCasillero(array $d): array
    {
        $t = CotizadorBox::tarifaPorDefecto() ?? throw ValidationException::withMessages(['casillero' => 'La empresa no tiene tarifas de casillero.']);

        return CotizadorBox::cobrar((float) $d['peso_kg'], $d['largo_cm'] ?? null, $d['ancho_cm'] ?? null, $d['alto_cm'] ?? null, $t);
    }

    private function tieneCasillero(): bool
    {
        return Branch::where('tipo', 'WAREHOUSE')->where('activa', true)->exists();
    }

    private function servicioJson(Servicio $s): array
    {
        $desde = DB::table('tarifa_rango')->join('tarifario', 'tarifario.id', '=', 'tarifa_rango.tarifario_id')->where('tarifario.servicio_id', $s->id)->min('tarifa_rango.importe_base');

        return ['id' => $s->id, 'codigo' => $s->codigo, 'nombre' => $s->nombre, 'ambito' => $s->ambito, 'horas_compromiso' => $s->horas_compromiso,
            /** "Entrega en 24 h". */
            'plazo' => $s->horas_compromiso ? "Entrega en {$s->horas_compromiso} h" : null, 'desde' => $desde !== null ? (float) $desde : null];
    }

    private function paginasEn(string $donde): array
    {
        return DB::table('pagina_web')->where('publicada', true)->where($donde, true)->orderBy('orden')->get(['slug', 'titulo'])
            ->map(fn ($p) => ['slug' => $p->slug, 'titulo' => $p->titulo])->values()->all();
    }

    private function fechaEstimada(Servicio $s): ?string
    {
        if (! $s->horas_compromiso) {
            return null;
        }
        $ahora = Carbon::parse(now()->format('Y-m-d H:i:s'));
        $corte = (string) ParametrosEmpresa::valor('operacion', 'hora_corte_recojos');
        $desde = $ahora->format('H:i') > $corte ? $ahora->copy()->addDay()->setTime(8, 0) : $ahora;
        $llega = $desde->copy()->addHours((int) $s->horas_compromiso);

        return ($llega->isSunday() ? $llega->addDay() : $llega)->toDateString();
    }
}
