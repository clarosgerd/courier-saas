<?php

namespace App\Support\Mensajero;

use App\Actions\Mostrador\AdmitirEnvioAction;
use App\Models\Branch;
use App\Models\Despacho;
use App\Models\Dispositivo;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\RangoNumeracion;
use App\Models\User;
use App\Support\Envios\ReglasTransporte;
use App\Support\Log\AlmacenLog;
use App\Support\Log\Despachos;
use App\Support\Log\ModoSimplificado;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-20/21 Mostrador móvil: sucursales pequeñas y agencias que atienden al público
 * con un celular y una impresora térmica Bluetooth.
 *
 * - Nueva guía en una sola pantalla, con o sin internet: numera con el rango del celular (o con el
 *   número de una guía de talonario escaneada) y cobra en efectivo, QR o cupón (canal MOSTRADOR_MOVIL o
 *   TALONARIO). En modo simplificado devuelve los rótulos a escribir en el sobre.
 * - Guías del día y despacho del día: las guías listas para despachar por destino final; "Emitir
 *   despacho" arma los manifiestos automáticos, cuenta los bultos (simplificado) o confirma cada uno
 *   leído (completo), emite y da salida.
 */
class MostradorMovil
{
    public const ZONA = 'America/La_Paz';

    public function __construct(
        private AdmitirEnvioAction $admision,
        private ModoSimplificado $simple,
        private Despachos $despachos,
        private AlmacenLog $almacen,
    ) {}

    /** Lo que la app necesita para el formulario: sucursal, ciudades frecuentes, chips y numeración del celular. */
    public function inicio(Branch $s, ?Dispositivo $disp): array
    {
        $frecuentes = DB::table('guia')->where('sucursal_origen_id', $s->id)->where('created_at', '>=', now()->subDays(60)->format('Y-m-d H:i:s'))
            ->whereNotNull('ciudad_destino_id')->selectRaw('ciudad_destino_id, count(*) as n')->groupBy('ciudad_destino_id')->orderByDesc('n')->limit(6)
            ->pluck('ciudad_destino_id');
        $ciudades = DB::table('ciudad')->whereIn('id', DB::table('branches')->where('activa', true)->whereNotNull('ciudad_id')->select('ciudad_id'))
            ->orderBy('nombre')->get(['id', 'codigo', 'nombre']);

        return [
            'sucursal' => ['id' => $s->id, 'abreviatura' => $s->abreviatura, 'nombre' => $s->name, 'modo_operacion' => $s->modo_operacion ?? 'COMPLETO'],
            /** Chips: las ciudades a las que más envía la sucursal (60 días), y todas las que tienen sucursal. */
            'ciudades_frecuentes' => $ciudades->whereIn('id', $frecuentes)->sortBy(fn ($c) => $frecuentes->search($c->id))->values(),
            'ciudades' => $ciudades->values(),
            'servicios' => DB::table('servicio')->where('activo', true)->orderBy('id')->get(['id', 'codigo', 'nombre']),
            ...collect(ReglasTransporte::catalogo())->only(['tipos_envio', 'categorias'])->all(),
            /** Rangos del celular para numerar sin conexión (siguiente libre de cada uno). */
            'numeracion' => $disp ? RangoNumeracion::where('dispositivo_id', $disp->id)->where('activo', true)->where('talonario', false)->orderBy('desde')
                ->get(['desde', 'hasta', 'siguiente'])->map(fn ($r) => ['desde' => (int) $r->desde, 'hasta' => (int) $r->hasta, 'siguiente' => (int) $r->siguiente,
                    'quedan' => max(0, (int) $r->hasta - (int) $r->siguiente + 1)])->values() : [],
        ];
    }

    /** "Escanear talonario": el número de una guía en papel prenumerada de esta sucursal, libre. */
    public function talonario(Branch $s, int $numero): array
    {
        $t = RangoNumeracion::where('tipo', 'GUIA')->where('talonario', true)->where('desde', '<=', $numero)->where('hasta', '>=', $numero)->first();
        $error = match (true) {
            ! $t => "La guía {$numero} no pertenece a ningún talonario entregado.",
            ! $t->activo => "El talonario de la guía {$numero} está anulado.",
            $t->sucursal_id !== null && $t->sucursal_id !== $s->id => "La guía {$numero} pertenece al talonario de otra sucursal.",
            Guia::withTrashed()->where('numero', $numero)->exists() => "La guía {$numero} ya está registrada.",
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages(['numero' => $error]);
        }

        return ['numero' => $numero, 'talonario' => ['id' => $t->id, 'desde' => (int) $t->desde, 'hasta' => (int) $t->hasta]];
    }

    /**
     * "Registrar e imprimir". `numero`: el de una guía de talonario (canal TALONARIO) o el que asignó el
     * celular sin conexión con su rango (canal MOSTRADOR_MOVIL); sin `numero`, la numeración automática.
     *
     * @return array{guia: Guia, pago: mixed, cambio: ?float, factura: mixed, pago_cupon: mixed, rotulos: ?array}
     */
    public function registrar(array $d, Branch $s, User $u, ?Dispositivo $disp): array
    {
        $numero = isset($d['numero']) ? (int) $d['numero'] : null;
        $esTalonario = $numero !== null && RangoNumeracion::where('tipo', 'GUIA')->where('talonario', true)
            ->where('desde', '<=', $numero)->where('hasta', '>=', $numero)->exists();
        if ($esTalonario) {
            $this->talonario($s, $numero);
        } elseif ($numero !== null) {
            $disp ?: throw ValidationException::withMessages(['numero' => 'Solo el celular aprobado trae su propio número de guía.']);
            RangoNumeracion::usarNumeroDeDispositivo($disp->id, $numero);
        }
        $r = $this->admision->admitir([...$d, 'guia_extra' => [...($d['guia_extra'] ?? []), 'canal' => $esTalonario ? 'TALONARIO' : 'MOSTRADOR_MOVIL',
            'recogida' => true, ...($numero !== null ? ['numero' => $numero] : [])]], $s, $u);
        $simplificada = ($s->modo_operacion ?? 'COMPLETO') === 'SIMPLIFICADO';

        return $r + ['rotulos' => $simplificada ? $this->simple->rotular($r['guia']) : null];
    }

    /** "Guías del día": lo registrado hoy en la sucursal. */
    public function guiasDelDia(Branch $s, string $fecha): Collection
    {
        $abr = Branch::pluck('abreviatura', 'id');

        return Guia::with('piezas:id,guia_id,codigo,etiqueta_estado')->where('sucursal_origen_id', $s->id)
            ->whereRaw("((created_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/La_Paz')::date = ?", [$fecha])->orderByDesc('created_at')->orderByDesc('numero')->limit(300)->get()
            ->map(fn (Guia $g) => [
                'id' => $g->id, 'numero' => $g->numero, 'canal' => $g->canal, 'estado' => $g->estado, 'destino' => $abr[$g->sucursal_destino_id] ?? null,
                'destinatario' => $g->destinatario['nombre'] ?? null, 'piezas' => $g->piezas->count(),
                'modalidad_pago' => $g->modalidad_pago, 'importe_total' => (float) $g->importe_total,
                'hora' => substr((string) $g->getRawOriginal('created_at'), 11, 5),
            ]);
    }

    /**
     * MSG-21: guías listas para despachar, por destino final (con su próximo nodo: un despacho va a
     * un solo próximo nodo). Las de número a mano van aparte ("Pega su sticker antes de despacharla").
     */
    public function porDespachar(Branch $s): array
    {
        $piezas = $this->simple->pendientesDeSucursal($s->id);
        [$manuales, $listas] = $piezas->partition(fn (Pieza $p) => $p->etiqueta_estado === 'MANUAL');

        return [
            'modo_operacion' => $s->modo_operacion ?? 'COMPLETO',
            /** Para "Emitir despacho": a quién se le entrega la carga (bus, aerolínea...). */
            'transportistas' => DB::table('transportista')->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'abreviatura', 'tipo_transporte'])
                ->map(fn ($t) => ['id' => $t->id, 'nombre' => $t->nombre, 'abreviatura' => $t->abreviatura, 'tipo_transporte' => $t->tipo_transporte])->values(),
            'destinos' => $listas->groupBy(fn (Pieza $p) => $p->guia->sucursal_destino_id)->map(function ($ps, $destino) use ($s) {
                $nodo = $this->almacen->proximoNodo($ps->first()->guia, $s->id);

                return [
                    'sucursal_destino_id' => (int) $destino, 'destino' => $this->almacen->abreviatura((int) $destino),
                    'proximo_nodo_id' => $nodo, 'proximo_nodo' => $this->almacen->abreviatura($nodo),
                    'piezas' => $ps->count(), 'peso_kg' => round((float) $ps->sum('peso_kg'), 2),
                    'guias' => $ps->groupBy('guia_id')->map(fn ($gp) => ['id' => $gp->first()->guia_id, 'numero' => $gp->first()->guia->numero,
                        'destinatario' => $gp->first()->guia->destinatario['nombre'] ?? null, 'piezas' => $gp->pluck('codigo')->values(),
                        'peso_kg' => round((float) $gp->sum('peso_kg'), 2), 'marcada' => true])->values(),
                ];
            })->sortBy('destino')->values()->all(),
            'con_numero_a_mano' => $manuales->map(fn (Pieza $p) => ['pieza' => $p->codigo, 'guia' => $p->guia->numero,
                'aviso' => 'Pega su sticker antes de despacharla'])->values()->all(),
        ];
    }

    /**
     * "Emitir despacho": con las guías marcadas (todas, si no vienen), crea el despacho a su próximo
     * nodo, arma los manifiestos por destino final, registra el conteo ("Entrego N bultos", modo
     * simplificado) o exige haber leído cada bulto (modo completo), emite y da salida.
     */
    public function emitirDespacho(Branch $s, array $d, User $u): Despacho
    {
        $piezas = $this->simple->pendientesDeSucursal($s->id)->where('etiqueta_estado', '<>', 'MANUAL')
            ->when(isset($d['guias']), fn ($c) => $c->whereIn('guia_id', $d['guias']))->values();
        if ($piezas->isEmpty()) {
            throw ValidationException::withMessages(['guias' => 'No hay guías listas para despachar.']);
        }
        $nodos = $piezas->map(fn (Pieza $p) => $this->almacen->proximoNodo($p->guia, $s->id))->unique()->values();
        if ($nodos->count() > 1) {
            throw ValidationException::withMessages(['guias' => 'Las guías marcadas van por caminos distintos ('
                .$nodos->map(fn ($n) => $this->almacen->abreviatura($n))->implode(', ').'): emití un despacho para cada uno.']);
        }
        $simplificada = ($s->modo_operacion ?? 'COMPLETO') === 'SIMPLIFICADO';
        if ($simplificada && ! isset($d['contado'])) {
            throw ValidationException::withMessages(['contado' => 'Contá los bultos que entregás al transportista ("Entrego N bultos").']);
        }
        if (! $simplificada) {
            // "Leer piezas": cada bulto que se entrega, leído.
            $leidas = collect($d['lecturas'] ?? [])->map(fn ($c) => Pieza::leida((string) $c)->value('id'))->filter()->unique();
            $faltan = $piezas->whereNotIn('id', $leidas->all());
            if ($faltan->isNotEmpty()) {
                abort(response()->json(['message' => 'Faltan '.$faltan->count().' bulto(s) por leer.', 'codigo' => 'FALTAN_BULTOS',
                    'faltan' => $faltan->pluck('codigo')->values(), 'errors' => ['lecturas' => ['Faltan bultos por leer.']]], 422));
            }
        }
        $despacho = $this->despachos->crear(['sucursal_id' => $s->id, 'sucursal_destino_id' => $nodos[0], 'transportista_id' => $d['transportista_id'],
            'guia_transportista' => $d['guia_transportista'] ?? null, 'salida_en' => $d['salida_en'],
            'descripcion' => 'Despacho del día (mostrador móvil)'], $u);
        $this->simple->armar($despacho, null, $u, $piezas->pluck('guia_id')->unique()->values()->all());
        if ($simplificada) {
            $this->simple->contar($despacho, 'SALIDA', (int) $d['contado'], $u);
        }
        $this->despachos->emitir($despacho, $u, $d['entregado_a'] ?? null, null);
        $this->despachos->salida($despacho, $u);

        return $despacho->fresh();
    }
}
