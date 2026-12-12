<?php

namespace App\Support\Log;

use App\Models\Branch;
use App\Models\Despacho;
use App\Models\Excepcion;
use App\Models\Guia;
use App\Models\ManifiestoItem;
use App\Models\Pieza;
use App\Models\UbicacionAlmacen;
use App\Models\User;
use App\Support\Calendario\Calendario;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Modo simplificado de operación (sección 6.20): sucursales que no escanean ni imprimen, con los
 * controles mínimos que no se pueden omitir.
 *
 * - Rótulo: lo que se escribe en el sobre ("LPZ 12346-5 · 1/1"), solo en sucursales simplificadas.
 * - Manifiestos automáticos: uno por destino final con las guías registradas que aún no viajan (las
 *   piezas con número a mano de contingencia quedan fuera: "Pega su sticker antes de despacharla").
 * - Conteo de bultos al salir y al llegar ("Entrego 4 bultos"): la diferencia es una excepción.
 * - Muestra aleatoria al recibir (por defecto 10 %, mínimo 3) verificada por los últimos dígitos.
 * - Escalamiento: con más de N diferencias en 30 días, la sucursal queda en recepción física
 *   obligatoria (no puede recibir en forma teórica ni por muestra).
 * - Estantes por regla: sucursal de origen + último dígito de la guía (SRE-6), sin escanear.
 */
class ModoSimplificado
{
    public const ZONA = 'America/La_Paz';

    public function __construct(private Despachos $despachos, private AlmacenLog $almacen) {}

    public static function simplificada(?int $sucursalId): bool
    {
        return $sucursalId !== null && Branch::whereKey($sucursalId)->value('modo_operacion') === 'SIMPLIFICADO';
    }

    /** Hasta qué fecha (Y-m-d) la sucursal debe recibir en forma física, o null. */
    public static function fisicaHasta(?int $sucursalId): ?string
    {
        $hasta = $sucursalId ? Branch::whereKey($sucursalId)->value('recepcion_fisica_hasta') : null;
        $hasta = $hasta ? substr((string) $hasta, 0, 10) : null;

        return $hasta && $hasta >= now()->setTimezone(self::ZONA)->toDateString() ? $hasta : null;
    }

    // ---- Rótulo -------------------------------------------------------------------------------

    /**
     * Rótulos de la guía (uno por pieza): destino + número con dígito verificador + pieza. Solo en
     * sucursales de origen en modo simplificado; las piezas quedan con etiqueta ROTULO.
     *
     * @return list<array{pieza: string, rotulo: string}>
     */
    public function rotular(Guia $g): array
    {
        if (! self::simplificada($g->sucursal_origen_id)) {
            throw ValidationException::withMessages(['guia' => 'La sucursal opera en modo completo: imprime el sticker o usa uno del kit.']);
        }
        $destino = $this->almacen->abreviatura($g->sucursal_destino_id);
        $piezas = $g->piezas()->orderBy('nro_pieza')->get();
        Pieza::whereIn('id', $piezas->whereIn('etiqueta_estado', ['PENDIENTE', 'IMPRESA', 'ROTULO'])->pluck('id'))->update(['etiqueta_estado' => 'ROTULO']);

        return $piezas->map(fn (Pieza $p) => ['pieza' => $p->codigo, 'rotulo' => $this->rotulo($g, $p, $destino)])->values()->all();
    }

    public function rotulo(Guia $g, Pieza $p, ?string $destino = null): string
    {
        $destino ??= $this->almacen->abreviatura($g->sucursal_destino_id);

        return "{$destino} {$g->numero}-{$g->digito_verif} · {$p->nro_pieza}/{$g->total_piezas}";
    }

    // ---- Manifiestos automáticos --------------------------------------------------------------

    /**
     * Lo que entraría en los manifiestos automáticos del despacho: piezas registradas en la sucursal de
     * origen que aún no viajan y cuyo próximo nodo es el destino del despacho, por destino final.
     *
     * @return array{destinos: list<array>, con_numero_a_mano: list<array>}
     */
    public function candidatas(Despacho $d): array
    {
        $piezas = $this->piezasPendientes($d);
        [$manuales, $listas] = $piezas->partition(fn (Pieza $p) => $p->etiqueta_estado === 'MANUAL');

        return [
            'destinos' => $listas->groupBy(fn (Pieza $p) => $p->guia->sucursal_destino_id)->map(fn ($ps, $destino) => [
                'sucursal_destino_id' => (int) $destino, 'destino' => $this->almacen->abreviatura((int) $destino),
                'guias' => $ps->pluck('guia_id')->unique()->count(), 'piezas' => $ps->count(), 'peso_kg' => round((float) $ps->sum('peso_kg'), 2),
                'detalle' => $ps->groupBy('guia_id')->map(fn ($gp) => ['guia' => $gp->first()->guia->numero, 'piezas' => $gp->pluck('codigo')->values()])->values(),
            ])->sortBy('destino')->values()->all(),
            /** Número escrito a mano (contingencia): no viajan hasta pegar su sticker (LOG-22). */
            'con_numero_a_mano' => $manuales->map(fn (Pieza $p) => ['pieza' => $p->codigo, 'guia' => $p->guia->numero,
                'aviso' => 'Pega su sticker antes de despacharla'])->values()->all(),
        ];
    }

    /** "Armar manifiestos automáticos": crea (o completa) un manifiesto por destino final. */
    public function armar(Despacho $d, ?array $destinos, User $user, ?array $guias = null): array
    {
        if ($d->estado !== 'ABIERTO') {
            throw ValidationException::withMessages(['despacho' => "El despacho {$d->numero} ya salió."]);
        }
        $piezas = $this->piezasPendientes($d)->where('etiqueta_estado', '<>', 'MANUAL')
            ->when($destinos, fn ($c) => $c->filter(fn (Pieza $p) => in_array($p->guia->sucursal_destino_id, $destinos, true)))
            ->when($guias !== null, fn ($c) => $c->whereIn('guia_id', $guias));
        if ($piezas->isEmpty()) {
            throw ValidationException::withMessages(['despacho' => 'No hay guías registradas pendientes de despachar hacia ese destino.']);
        }
        DB::transaction(function () use ($d, $piezas, $user) {
            foreach ($piezas->groupBy(fn (Pieza $p) => $p->guia->sucursal_destino_id) as $destino => $ps) {
                $m = $this->despachos->manifiesto($d, (int) $destino);
                foreach ($ps as $p) {
                    ManifiestoItem::create(['manifiesto_id' => $m->id, 'pieza_id' => $p->id]);
                    $p->update(['ubicacion_id' => null]);
                    $this->almacen->registrar($user, $d->sucursal_origen_id, 'CARGA_VEHICULO', $p->codigo, 'OK', null, $p, null, "Manifiesto automático del despacho {$d->numero}");
                }
            }
        });

        return ['manifiestos' => $piezas->pluck('guia.sucursal_destino_id')->unique()->count(), 'piezas' => $piezas->count()];
    }

    private function piezasPendientes(Despacho $d): Collection
    {
        return $this->pendientesDeSucursal($d->sucursal_origen_id)
            ->filter(fn (Pieza $p) => $this->almacen->proximoNodo($p->guia, $d->sucursal_origen_id) === $d->sucursal_destino_id)->values();
    }

    /** Piezas registradas en la sucursal (origen) que todavía no viajan: sin manifiesto activo ni contenedor. */
    public function pendientesDeSucursal(int $s): Collection
    {
        return Pieza::with('guia')
            ->whereHas('guia', fn ($q) => $q->where('sucursal_origen_id', $s)->whereNotIn('estado', ['ANU', 'ENT'])->whereNull('retenida_en'))
            ->whereIn('estado', ['REC', 'ALO'])
            ->where(fn ($q) => $q->whereNull('contenedor_id')->orWhereHas('contenedorActual', fn ($c) => $c->whereNotIn('estado', ['ABIERTO', 'CERRADO', 'DESPACHADO'])))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('manifiesto_item as mi')->join('manifiesto as m', 'm.id', '=', 'mi.manifiesto_id')
                ->whereColumn('mi.pieza_id', 'pieza.id')->where('mi.estado', '<>', 'SOBRANTE')->whereIn('m.estado', Despachos::MANIFIESTO_ACTIVO))
            ->orderBy('codigo')->get();
    }

    // ---- Conteo de bultos ---------------------------------------------------------------------

    /** Bultos del despacho: cada ítem de sus manifiestos (contenedor o pieza suelta). */
    public function esperado(Despacho $d): int
    {
        return $this->despachos->items($d)->where('estado', '<>', 'SOBRANTE')->count();
    }

    public function conteo(Despacho $d, string $momento): ?object
    {
        return DB::table('conteo_bultos')->where('traspaso', 'DESPACHO')->where('referencia_id', $d->id)->where('momento', $momento)->first();
    }

    /**
     * "Entrego 4 bultos" (SALIDA, antes de la salida) o "Recibo 3 bultos" (LLEGADA, antes de recibir).
     *
     * @return array{momento: string, esperado: int, contado: int, diferencia: int, recepcion_fisica_hasta: ?string}
     */
    public function contar(Despacho $d, string $momento, int $contado, User $user): array
    {
        $salida = $momento === 'SALIDA';
        if ($salida ? $d->estado !== 'ABIERTO' : ($d->estado !== 'EN_TRANSITO' || $d->recepcion_teorica_en)) {
            throw ValidationException::withMessages(['contado' => $salida ? 'El despacho ya salió.' : 'El conteo de llegada se hace antes de recibir el despacho.']);
        }
        if ($this->conteo($d, $momento)) {
            throw ValidationException::withMessages(['contado' => 'Los bultos de este despacho ya se contaron.']);
        }
        $sucursal = $salida ? $d->sucursal_origen_id : $d->sucursal_destino_id;
        $esperado = $this->esperado($d);
        DB::transaction(function () use ($d, $momento, $contado, $user, $sucursal, $esperado, $salida) {
            DB::table('conteo_bultos')->insert(['traspaso' => 'DESPACHO', 'referencia_id' => $d->id, 'momento' => $momento, 'sucursal_id' => $sucursal,
                'esperado' => $esperado, 'contado' => $contado, 'contado_por' => $user->id, 'contado_en' => now()->format('Y-m-d H:i:s')]);
            if ($contado !== $esperado) {
                Excepcion::create(['tipo' => 'CONTEO_DIFERENCIA', 'severidad' => 'ALTA', 'sucursal_id' => $sucursal,
                    'detalle' => "Despacho {$d->numero}, ".($salida ? 'salida' : 'llegada').": se esperaban {$esperado} bultos y se contaron {$contado}."]);
                $this->evaluarEscalamiento($sucursal);
            }
        });

        return ['momento' => $momento, 'esperado' => $esperado, 'contado' => $contado, 'diferencia' => $contado - $esperado,
            'recepcion_fisica_hasta' => self::fisicaHasta($sucursal)];
    }

    // ---- Conteo de bultos de un minidespacho --------------------------------------------------

    public function conteoMinidespacho(object $m, string $momento): ?object
    {
        return DB::table('conteo_bultos')->where('traspaso', 'MINIDESPACHO')->where('referencia_id', $m->id)->where('momento', $momento)->first();
    }

    /** Esperado y lo contado al entregar (SALIDA) y al recibir (LLEGADA), para el JSON del minidespacho. */
    public function bultosMinidespacho(object $m): array
    {
        $c = fn (string $momento) => ($x = $this->conteoMinidespacho($m, $momento)) ? ['contado' => (int) $x->contado, 'diferencia' => (int) $x->diferencia] : null;

        return ['esperado' => DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->count(), 'salida' => $c('SALIDA'), 'llegada' => $c('LLEGADA'),
            /** Sucursal simplificada: hay que contar al recibir antes de "Recibir todo". */
            'conteo_obligatorio' => self::simplificada((int) $m->sucursal_id)];
    }

    /**
     * Conteo de bultos de un minidespacho: reparto, la oficina al entregarlo (SALIDA) y el mensajero al
     * recibirlo (LLEGADA); recolección, el mensajero al entregarlo (SALIDA) y la oficina en la playa
     * (LLEGADA). Antes de recibirlo; la diferencia es una excepción de la sucursal.
     *
     * @return array{momento: string, esperado: int, contado: int, diferencia: int, recepcion_fisica_hasta: ?string}
     */
    public function contarMinidespacho(object $m, string $momento, int $contado, User $u): array
    {
        if (in_array($m->estado, ['RECIBIDO', 'CON_DIFERENCIAS', 'ANULADO'], true) || ($m->modo_recepcion && $momento === 'LLEGADA')) {
            throw ValidationException::withMessages(['contado' => 'El conteo se hace antes de recibir el minidespacho.']);
        }
        if ($this->conteoMinidespacho($m, $momento)) {
            throw ValidationException::withMessages(['contado' => 'Los bultos de este minidespacho ya se contaron.']);
        }
        $esperado = DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->count();
        $codigo = Minidespachos::codigo($m);
        DB::transaction(function () use ($m, $momento, $contado, $u, $esperado, $codigo) {
            DB::table('conteo_bultos')->insert(['traspaso' => 'MINIDESPACHO', 'referencia_id' => $m->id, 'momento' => $momento, 'sucursal_id' => $m->sucursal_id,
                'esperado' => $esperado, 'contado' => $contado, 'contado_por' => $u->id, 'contado_en' => now()->format('Y-m-d H:i:s')]);
            if ($contado !== $esperado) {
                Excepcion::create(['tipo' => 'CONTEO_DIFERENCIA', 'severidad' => 'ALTA', 'sucursal_id' => $m->sucursal_id,
                    'detalle' => "Minidespacho {$codigo} (".mb_strtolower($m->tipo).'), '.($momento === 'SALIDA' ? 'entrega' : 'recepción')
                        .": se esperaban {$esperado} bultos y se contaron {$contado}."]);
                $this->evaluarEscalamiento((int) $m->sucursal_id);
            }
        });

        return ['momento' => $momento, 'esperado' => $esperado, 'contado' => $contado, 'diferencia' => $contado - $esperado,
            'recepcion_fisica_hasta' => self::fisicaHasta((int) $m->sucursal_id)];
    }

    /**
     * Antes de recibir sin leer pieza por pieza (teórica o por muestra): en una sucursal simplificada,
     * el conteo de llegada; con recepción física obligatoria (escalamiento), solo la física — esto
     * último vale para la sucursal que recibe (LOG-19), no para el mensajero.
     */
    public function exigirAntesDeRecibir(object $m, bool $laSucursalRecibe): void
    {
        if ($laSucursalRecibe && ($hasta = self::fisicaHasta((int) $m->sucursal_id))) {
            $mensaje = 'Por diferencias recientes, esta sucursal debe recibir uno a uno hasta el '.date('d/m/Y', strtotime($hasta)).'.';
            abort(response()->json(['message' => $mensaje, 'codigo' => 'RECEPCION_FISICA_OBLIGATORIA', 'errors' => ['minidespacho' => [$mensaje]]], 422));
        }
        if (self::simplificada((int) $m->sucursal_id) && ! $this->conteoMinidespacho($m, 'LLEGADA')) {
            abort(response()->json(['message' => 'Contá los bultos que recibís ("Recibo N bultos") antes de recibir el minidespacho.',
                'codigo' => 'FALTA_CONTEO', 'errors' => ['minidespacho' => ['Falta el conteo de bultos.']]], 422));
        }
    }

    // ---- Muestra aleatoria --------------------------------------------------------------------

    /** Elige la muestra entre las piezas que se quedan en esta sucursal (10 %, mínimo 3). */
    public function elegirMuestra(Despacho $d): void
    {
        $pct = (int) ParametrosEmpresa::valor('simplificado', 'muestra_pct');
        $min = (int) ParametrosEmpresa::valor('simplificado', 'muestra_min');
        $candidatas = $this->piezasQueSeQuedan($d);
        $n = min($candidatas->count(), max($min, (int) ceil($candidatas->count() * $pct / 100)));
        DB::table('muestra_recepcion')->insertOrIgnore($candidatas->shuffle()->take($n)
            ->map(fn (Pieza $p) => ['despacho_id' => $d->id, 'pieza_id' => $p->id])->values()->all());
    }

    /** @return list<array{pieza: string, guia: int, destinatario: ?string, verificada: bool}> */
    public function muestra(Despacho $d): array
    {
        return DB::table('muestra_recepcion as m')->join('pieza', 'pieza.id', '=', 'm.pieza_id')->join('guia', 'guia.id', '=', 'pieza.guia_id')
            ->where('m.despacho_id', $d->id)->orderBy('guia.numero')->orderBy('pieza.nro_pieza')
            ->get(['pieza.codigo', 'guia.numero', 'guia.destinatario', 'm.verificada_en'])
            ->map(fn ($r) => ['pieza' => $r->codigo, 'guia' => (int) $r->numero,
                'destinatario' => json_decode((string) $r->destinatario, true)['nombre'] ?? null, 'verificada' => $r->verificada_en !== null])
            ->all();
    }

    /** El operador escribe los últimos dígitos (con o sin el verificador) de una pieza de la muestra. */
    public function verificar(Despacho $d, string $digitos, User $user): string
    {
        $this->exigirMuestraAbierta($d);
        $dig = preg_replace('/\D/', '', $digitos);
        if ($dig === '') {
            throw ValidationException::withMessages(['digitos' => 'Escribe al menos 3 dígitos.']);
        }
        // Con menos de 3 dígitos solo vale el número completo (guías de numeración corta).
        $patron = strlen($dig) < 3 ? $dig : '%'.$dig;
        $pendientes = DB::table('muestra_recepcion as m')->join('pieza', 'pieza.id', '=', 'm.pieza_id')->join('guia', 'guia.id', '=', 'pieza.guia_id')
            ->where('m.despacho_id', $d->id)->whereNull('m.verificada_en')
            ->where(fn ($q) => $q->whereRaw('guia.numero::text LIKE ?', [$patron])->orWhereRaw('(guia.numero::text || guia.digito_verif::text) LIKE ?', [$patron]))
            ->orderBy('pieza.nro_pieza')->get(['m.pieza_id', 'pieza.codigo', 'pieza.guia_id']);
        if ($pendientes->isEmpty()) {
            throw ValidationException::withMessages(['digitos' => "Ninguna pieza pendiente de la muestra termina en {$dig}."]);
        }
        // Varias piezas de la misma guía: el operador encontró una de ellas.
        if ($pendientes->pluck('guia_id')->unique()->count() > 1) {
            throw ValidationException::withMessages(['digitos' => "Hay {$pendientes->count()} piezas de la muestra que terminan en {$dig}: escribe más dígitos."]);
        }
        DB::table('muestra_recepcion')->where('despacho_id', $d->id)->where('pieza_id', $pendientes[0]->pieza_id)
            ->update(['verificada_en' => now()->format('Y-m-d H:i:s'), 'verificada_por' => $user->id]);

        return $pendientes[0]->codigo;
    }

    /** Cierra la muestra: "Muestra correcta" o, si falta alguna, "Recibir en forma física" (excepción). */
    public function cerrarMuestra(Despacho $d, User $user): string
    {
        $this->exigirMuestraAbierta($d);
        $faltan = DB::table('muestra_recepcion')->where('despacho_id', $d->id)->whereNull('verificada_en')->count();
        $resultado = $faltan === 0 ? 'MUESTRA_CORRECTA' : 'PASAR_A_FISICA';
        DB::transaction(function () use ($d, $faltan, $resultado) {
            $d->update(['muestra_resultado' => $resultado] + ($faltan ? ['estado' => 'CON_DIFERENCIAS'] : []));
            if ($faltan) {
                Excepcion::create(['tipo' => 'MUESTRA_FALLIDA', 'severidad' => 'ALTA', 'sucursal_id' => $d->sucursal_destino_id,
                    'detalle' => "Despacho {$d->numero}: {$faltan} pieza(s) de la muestra no aparecieron; recibir en forma física."]);
                $this->evaluarEscalamiento($d->sucursal_destino_id);
            }
        });

        return $resultado;
    }

    private function exigirMuestraAbierta(Despacho $d): void
    {
        if ($d->recepcion_modo !== 'ALEATORIA' || $d->muestra_resultado) {
            throw ValidationException::withMessages(['digitos' => $d->muestra_resultado ? 'La muestra ya se cerró.' : 'Este despacho no se recibió por muestra.']);
        }
    }

    // ---- Escalamiento -------------------------------------------------------------------------

    /** Con más de N diferencias en 30 días, la sucursal queda en recepción física obligatoria. */
    public function evaluarEscalamiento(int $sucursalId): bool
    {
        $max = (int) ParametrosEmpresa::valor('simplificado', 'max_diferencias_30d');
        $dias = (int) ParametrosEmpresa::valor('simplificado', 'dias_fisica_obligatoria');
        $n = $this->diferencias($sucursalId)->count();
        if ($n <= $max) {
            return false;
        }
        $hasta = now()->setTimezone(self::ZONA)->addDays($dias)->toDateString();
        Branch::whereKey($sucursalId)->where(fn ($q) => $q->whereNull('recepcion_fisica_hasta')->orWhere('recepcion_fisica_hasta', '<', $hasta))
            ->update(['recepcion_fisica_hasta' => $hasta, 'motivo_escalamiento' => "{$n} diferencias en los últimos 30 días (máximo {$max})"]);

        return true;
    }

    /** Diferencias de conteo y muestras fallidas de los últimos 30 días. */
    public function diferencias(int $sucursalId): Collection
    {
        return Excepcion::where('sucursal_id', $sucursalId)->whereIn('tipo', ['CONTEO_DIFERENCIA', 'MUESTRA_FALLIDA'])
            ->where('detectada_en', '>=', now()->subDays(30)->format('Y-m-d H:i:s'))->orderByDesc('detectada_en')->get();
    }

    /** ADM-03 "Estado de control" de la sucursal. */
    public function control(Branch $b): array
    {
        $dif = $this->diferencias($b->id);
        $hasta = self::fisicaHasta($b->id);

        return [
            'diferencias_30d' => $dif->count(),
            'maximo_diferencias_30d' => (int) ParametrosEmpresa::valor('simplificado', 'max_diferencias_30d'),
            'ultimo_conteo_con_diferencia' => DB::table('conteo_bultos')->where('sucursal_id', $b->id)->where('diferencia', '<>', 0)->max('contado_en'),
            'recepcion_fisica_obligatoria' => $hasta !== null,
            'banner' => $hasta ? 'Recepción física obligatoria hasta el '.date('d/m/Y', strtotime($hasta))." ({$dif->count()} diferencias en 30 días)" : null,
            'excepciones' => $dif->map(fn (Excepcion $e) => ['id' => $e->id, 'tipo' => $e->tipo, 'detalle' => $e->detalle,
                'detectada_en' => Calendario::local($e->getRawOriginal('detectada_en')), 'estado' => $e->estado])->values()->all(),
            /** Los 5 controles mínimos que se mantienen en modo simplificado (no editables). */
            'controles_minimos' => [
                'Guía registrada antes de salir (destino, remitente, destinatario, celular, tipo)',
                'Rótulo con destino y número con dígito verificador (LPZ 12346-5)',
                'Conteo de bultos al salir y al llegar',
                'Muestra aleatoria al recibir, verificada por los últimos dígitos',
                'Prueba de entrega con foto y firma',
            ],
        ];
    }

    // ---- Estantes por regla -------------------------------------------------------------------

    /**
     * "Guardar en estantes": cada pieza que se queda en esta sucursal va al estante de su sucursal de
     * origen y el último dígito de la guía (SRE-6), sin escanear.
     *
     * @return list<array{pieza: string, guia: int, estante: string}>
     */
    public function guardarEnEstantes(Despacho $d, User $user): array
    {
        if (! $d->recepcion_teorica_en) {
            throw ValidationException::withMessages(['numero' => 'Primero recibí el despacho.']);
        }
        $almacen = DB::table('almacen')->where('sucursal_id', $d->sucursal_destino_id)->where('activo', true)
            ->orderByRaw("tipo = 'GENERAL' desc")->orderBy('id')->value('id')
            ?? throw ValidationException::withMessages(['numero' => 'La sucursal no tiene un almacén activo.']);
        $piezas = $this->piezasQueSeQuedan($d)->filter(fn (Pieza $p) => $p->contenedor_id === null && $p->guia->sucursal_destino_id === $d->sucursal_destino_id);
        $origenes = Branch::whereIn('id', $piezas->pluck('guia.sucursal_origen_id')->unique())->pluck('abreviatura', 'id');

        return DB::transaction(fn () => $piezas->map(function (Pieza $p) use ($d, $almacen, $origenes, $user) {
            $codigo = ($origenes[$p->guia->sucursal_origen_id] ?? 'SUC').'-'.substr((string) $p->guia->numero, -1);
            $u = UbicacionAlmacen::firstOrCreate(['almacen_id' => $almacen, 'codigo' => $codigo], ['tipo' => 'ESTANTE', 'descripcion' => 'Estante por regla (origen y último dígito)']);
            $this->almacen->llegada($p, $d->sucursal_destino_id, $user);
            $p->update(['ubicacion_id' => $u->id]);
            $this->almacen->registrar($user, $d->sucursal_destino_id, 'UBICACION', $p->codigo, 'OK', null, $p, $u, "Estante por regla, despacho {$d->numero}");

            return ['pieza' => $p->codigo, 'guia' => (int) $p->guia->numero, 'estante' => $codigo];
        })->sortBy('estante')->values()->all());
    }

    /** Piezas de los manifiestos que terminan en esta sucursal. */
    private function piezasQueSeQuedan(Despacho $d): Collection
    {
        return $d->manifiestos()->where('manifiesto.sucursal_destino_id', $d->sucursal_destino_id)->pluck('manifiesto.id')
            ->flatMap(fn ($m) => $this->despachos->piezas($d, $m))->unique('id')->values();
    }
}
