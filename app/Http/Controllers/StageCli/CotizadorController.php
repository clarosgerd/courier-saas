<?php

namespace App\Http\Controllers\StageCli;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Direccion;
use App\Models\Recargo;
use App\Models\Servicio;
use App\Models\TipoEmbalaje;
use App\Models\ZonaReparto;
use App\Support\Cli\LibretaCliente;
use App\Support\Envios\ReglasTransporte;
use App\Support\ParametrosEmpresa;
use App\Support\Tarifas\CotizadorEnvio;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageCLI · CLI-04 Cotizador: precio y plazo antes de registrar, una tarjeta por servicio. Usa el
 * mismo motor que el mostrador y la guía real (`CotizadorEnvio`), con el tarifario del cliente. Lo
 * puede usar también una cuenta todavía pendiente de aprobación ("Cotizar mientras tanto").
 *
 * - Peso tarifable: el mayor entre el real y el volumétrico de cada pieza (según el factor del servicio),
 *   redondeado al medio kilo hacia arriba (`fn_peso_tarifable`).
 * - Sobre: sin medidas, solo peso (hasta el máximo del embalaje, 1 kg por defecto).
 * - Sin cobertura: el punto de entrega cae fuera de las zonas de reparto de una ciudad que las tiene.
 * - Fecha estimada: ahora (o mañana a las 08:00 si ya pasó la hora de corte de recojos) + las horas
 *   comprometidas del servicio; si cae domingo, el lunes.
 */
#[Group('CLI-04 Cotizador', weight: 4)]
class CotizadorController extends CliController
{
    public function __construct(private CotizadorEnvio $cotizador) {}

    #[BodyParameter('origen', type: 'array{ciudad_id?: int, direccion_id?: int, sucursal_id?: int}', description: 'Ciudad, una dirección propia (recojo) o la sucursal donde lo deja.', required: true)]
    #[BodyParameter('destino', type: 'array{ciudad_id?: int, direccion_id?: int, lat?: float, lng?: float, sucursal_id?: int}', description: 'Ciudad (y opcionalmente el punto en el mapa), una dirección de la libreta o la sucursal donde retira.', required: true)]
    #[BodyParameter('piezas', type: 'list<array{tipo_embalaje?: string, peso_kg: float, largo_cm?: float, ancho_cm?: float, alto_cm?: float, cantidad?: int}>', description: '`cantidad` repite la pieza (piezas iguales). Un SOBRE no lleva medidas.', required: true)]
    #[BodyParameter('seguro', type: 'array{categoria: string, valor_asegurado: float}|null', description: 'ELECTRONICO, FRAGIL o GENERAL.')]
    #[BodyParameter('modalidad_pago', type: "'PREPAGO'|'COLLECT'|'COD'|'CREDITO'", description: 'COD suma el recargo por contra entrega.')]
    #[BodyParameter('monto_cod', type: 'float|null', description: 'Obligatorio con COD.')]
    #[BodyParameter('servicio_id', type: 'int|null', description: 'Solo ese servicio (al recalcular en el paso 3 de la pre-guía).')]
    public function __invoke(Request $request, LibretaCliente $libreta): JsonResponse
    {
        $d = $request->validate([
            'origen' => ['required', 'array'],
            'origen.ciudad_id' => ['nullable', 'integer', Rule::exists('ciudad', 'id')->where('activo', true)],
            'origen.direccion_id' => ['nullable', 'integer'],
            'origen.sucursal_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('activa', true)],
            'destino' => ['required', 'array'],
            'destino.ciudad_id' => ['nullable', 'integer', Rule::exists('ciudad', 'id')->where('activo', true)],
            'destino.direccion_id' => ['nullable', 'integer'],
            'destino.lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:destino.lng'],
            'destino.lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:destino.lat'],
            'destino.sucursal_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('activa', true)],
            'piezas' => ['required', 'array', 'list', 'min:1', 'max:'.CreateGuiaAction::MAX_PIEZAS],
            'piezas.*.tipo_embalaje' => ['nullable', 'string', Rule::exists('tipo_embalaje', 'codigo')],
            'piezas.*.peso_kg' => ['required', 'numeric', 'gt:0', 'max:99999'],
            ...ReglasTransporte::reglas(),
            'piezas.*.largo_cm' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'piezas.*.ancho_cm' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'piezas.*.alto_cm' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'piezas.*.cantidad' => ['nullable', 'integer', 'min:1', 'max:'.CreateGuiaAction::MAX_PIEZAS],
            'seguro' => ['nullable', 'array'],
            'seguro.categoria' => ['required_with:seguro', Rule::in(['ELECTRONICO', 'FRAGIL', 'GENERAL'])],
            'seguro.valor_asegurado' => ['required_with:seguro', 'numeric', 'min:0.01'],
            'modalidad_pago' => ['nullable', Rule::in(['PREPAGO', 'COLLECT', 'COD', 'CREDITO'])],
            'monto_cod' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'required_if:modalidad_pago,COD'],
            'servicio_id' => ['nullable', 'integer'],
        ], [], ['origen.ciudad_id' => 'ciudad de origen', 'destino.ciudad_id' => 'ciudad de destino']);

        $cliente = $this->cliente($request);
        [$ciudadOrigen, $sucursalOrigen] = $this->origen($d['origen'], $libreta, $cliente);
        [$ciudadDestino, $direccionEntrega, $punto, $zona, $cobertura] = $this->destino($d['destino'], $libreta, $cliente);
        $piezas = $this->piezas($d['piezas']);

        $servicios = Servicio::paraCliente($cliente)
            ->when($d['servicio_id'] ?? null, fn ($q, $id) => $q->whereKey($id))->orderBy('nombre')->get();
        if (($d['servicio_id'] ?? null) && $servicios->isEmpty()) {
            throw ValidationException::withMessages(['servicio_id' => 'Ese servicio no está disponible.']);
        }
        $nombresRecargo = Recargo::pluck('nombre', 'codigo');

        $tarjetas = $servicios->map(function (Servicio $s) use ($d, $cliente, $ciudadOrigen, $ciudadDestino, $sucursalOrigen, $direccionEntrega, $punto, $zona, $cobertura, $piezas, $nombresRecargo) {
            $motivo = match (true) {
                ! $cobertura => 'SIN_COBERTURA',
                ! empty($d['seguro']) && ! $s->admite_seguro => 'SIN_SEGURO',
                default => null,
            };
            $c = $this->cotizador->cotizar([
                'cliente' => $cliente, 'servicio' => $s, 'ciudad_origen_id' => $ciudadOrigen, 'ciudad_destino_id' => $ciudadDestino,
                'sucursal_origen' => $sucursalOrigen, 'direccion_entrega_id' => $direccionEntrega, 'punto_entrega' => $punto,
                'piezas' => $piezas, 'modalidad_pago' => $d['modalidad_pago'] ?? 'PREPAGO', 'monto_cod' => $d['monto_cod'] ?? 0,
                'seguro' => $motivo === 'SIN_SEGURO' ? null : ($d['seguro'] ?? null),
            ]);
            $motivo ??= $c['excede_peso'] ? 'EXCEDE_PESO' : ($c['tiene_tarifa'] ? null : 'SIN_TARIFA');

            return [
                'servicio' => ['id' => $s->id, 'codigo' => $s->codigo, 'nombre' => $s->nombre, 'ambito' => $s->ambito, 'horas_compromiso' => $s->horas_compromiso],
                'disponible' => $motivo === null,
                /** null; SIN_TARIFA (no hace esa ruta), SIN_SEGURO (no admite seguro), SIN_COBERTURA ("No llegamos a esa zona todavía") o EXCEDE_PESO. */
                'motivo' => $motivo,
                /** Con EXCEDE_PESO: "Más de 70 kg: elige el servicio Carga". */
                'aviso' => $motivo === 'EXCEDE_PESO' ? $c['excede_peso'] : null,
                'total' => $motivo === null ? $c['total'] : null,
                'desglose' => $motivo === null ? [
                    'flete' => $c['flete'],
                    'recargos' => collect($c['recargos'])->map(fn ($r) => ['codigo' => $r['concepto'], 'nombre' => $nombresRecargo[$r['concepto']] ?? $r['concepto'], 'importe' => $r['importe']])->values(),
                    'seguro' => $c['seguro'],
                ] : null,
                'peso_real_kg' => $c['peso_real_kg'],
                'peso_volumetrico_kg' => $c['peso_volumetrico_kg'],
                'peso_tarifable_kg' => $c['peso_tarifable_kg'],
                'cantidad_piezas' => $c['cantidad_piezas'],
                /** YYYY-MM-DD ("Llega el jueves 21"); null si el servicio no tiene plazo comprometido. */
                'fecha_estimada' => $this->fechaEstimada($s),
                'zona_extendida' => (bool) $zona?->es_extendida,
            ];
        })->sortBy(fn ($t) => [$t['disponible'] ? 0 : 1, $t['total'] ?? PHP_INT_MAX])->values();

        return response()->json(['data' => [
            'origen' => ['ciudad' => $this->ciudad($ciudadOrigen), 'sucursal_id' => $sucursalOrigen?->id],
            'destino' => [
                'ciudad' => $this->ciudad($ciudadDestino),
                'zona' => $zona ? ['id' => $zona->id, 'codigo' => $zona->codigo, 'nombre' => $zona->nombre, 'es_extendida' => (bool) $zona->es_extendida] : null,
                'cobertura' => $cobertura,
            ],
            'servicios' => $tarjetas,
            'nota' => 'Cobramos el mayor entre el peso real y el volumétrico (largo × ancho × alto ÷ factor del servicio), redondeado al medio kilo hacia arriba.',
        ]]);
    }

    /** @return array{0: int, 1: Branch|null} ciudad de origen y sucursal (la elegida, o la primera de esa ciudad) */
    private function origen(array $o, LibretaCliente $libreta, $cliente): array
    {
        if (! empty($o['sucursal_id'])) {
            $s = Branch::find($o['sucursal_id']);

            return [(int) $s->ciudad_id, $s];
        }
        if (! empty($o['direccion_id'])) {
            $dir = $libreta->consulta($cliente)->find($o['direccion_id']) ?? throw ValidationException::withMessages(['origen.direccion_id' => 'Esa dirección no está en tu libreta.']);
            $ciudad = (int) $dir->ciudad_id;
        } else {
            $ciudad = (int) ($o['ciudad_id'] ?? 0) ?: throw ValidationException::withMessages(['origen.ciudad_id' => 'Indicá la ciudad de origen.']);
        }

        return [$ciudad, Branch::where('ciudad_id', $ciudad)->where('activa', true)->orderBy('id')->first()];
    }

    /** @return array{0: int, 1: int|null, 2: string|null, 3: ZonaReparto|null, 4: bool} ciudad, dirección, punto (EWKT), zona, cobertura */
    private function destino(array $o, LibretaCliente $libreta, $cliente): array
    {
        if (! empty($o['sucursal_id'])) { // retira en sucursal: siempre hay cobertura
            return [(int) Branch::whereKey($o['sucursal_id'])->value('ciudad_id'), null, null, null, true];
        }
        $direccion = null;
        if (! empty($o['direccion_id'])) {
            /** @var Direccion|null $direccion */
            $direccion = $libreta->delCliente($cliente)->find($o['direccion_id'])
                ?? throw ValidationException::withMessages(['destino.direccion_id' => 'Esa dirección no está en tu libreta.']);
            $ciudad = (int) $direccion->ciudad_id;
            $punto = DB::table('direccion')->where('id', $direccion->id)->value(DB::raw('ST_AsEWKT(punto)'));
        } else {
            $ciudad = (int) ($o['ciudad_id'] ?? 0) ?: throw ValidationException::withMessages(['destino.ciudad_id' => 'Indicá la ciudad de destino.']);
            $punto = isset($o['lat'], $o['lng']) ? sprintf('SRID=4326;POINT(%F %F)', (float) $o['lng'], (float) $o['lat']) : null;
        }

        $zonaId = $direccion?->zona_reparto_id ?? ($punto ? DB::selectOne('select fn_zona_de_punto(?::geography) as id', [$punto])->id : null);
        $zona = $zonaId ? ZonaReparto::find($zonaId) : null;
        // Sin cobertura: hay punto, la ciudad tiene zonas de reparto y el punto no cae en ninguna.
        $ciudadConZonas = ZonaReparto::where('activa', true)->whereIn('sucursal_id', Branch::where('ciudad_id', $ciudad)->select('id'))->exists();
        $cobertura = ! ($punto && $ciudadConZonas && ! $zona);

        return [$ciudad, $direccion?->id, $punto, $zona, $cobertura];
    }

    /** Expande `cantidad` y aplica las reglas del embalaje (sobre: sin medidas y con peso máximo). */
    private function piezas(array $piezas): array
    {
        $embalajes = TipoEmbalaje::all()->keyBy('codigo');
        $resultado = [];
        foreach ($piezas as $i => $p) {
            $tipo = $embalajes[$p['tipo_embalaje'] ?? ''] ?? null;
            if ($tipo && ! $tipo->requiere_dimensiones) {
                $p['largo_cm'] = $p['ancho_cm'] = $p['alto_cm'] = null;
            }
            if ($tipo?->peso_maximo_kg !== null && (float) $p['peso_kg'] > (float) $tipo->peso_maximo_kg) {
                throw ValidationException::withMessages(["piezas.{$i}.peso_kg" => 'Un '.mb_strtolower($tipo->descripcion).' admite hasta '.(float) $tipo->peso_maximo_kg.' kg; elegí caja o bolsa.']);
            }
            $cantidad = (int) ($p['cantidad'] ?? 1);
            unset($p['cantidad']);
            array_push($resultado, ...array_fill(0, $cantidad, $p));
        }
        if (count($resultado) > CreateGuiaAction::MAX_PIEZAS) {
            throw ValidationException::withMessages(['piezas' => 'Un envío admite hasta '.CreateGuiaAction::MAX_PIEZAS.' piezas.']);
        }

        return $resultado;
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

    private function ciudad(int $id): ?array
    {
        $c = Ciudad::find($id);

        return $c ? ['id' => $c->id, 'nombre' => $c->nombre] : null;
    }
}
