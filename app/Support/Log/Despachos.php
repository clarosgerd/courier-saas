<?php

namespace App\Support\Log;

use App\Models\Contenedor;
use App\Models\Despacho;
use App\Models\GuiaTramo;
use App\Models\Itinerario;
use App\Models\Manifiesto;
use App\Models\ManifiestoItem;
use App\Models\Pieza;
use App\Models\User;
use App\Support\Air\Interlinea;
use App\Support\Excepciones\MotorExcepciones;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-09 Despachos y manifiestos y LOG-10 Recepción y desconsolidación.
 *
 * Despacho: un viaje de un transportista entre dos sucursales (por un itinerario). Se le agregan
 * contenedores cerrados o piezas sueltas leyendo su código; cada uno entra al manifiesto de su
 * destino final (el destino del contenedor, que es donde se abre, o el de la guía de la pieza):
 * "Despacho 1001 SCZ → LPZ con los manifiestos LPZ, ORU y EAL". Emitir (quién recibe, firma) y
 * salida (en tránsito: evento DES por pieza, tramo EN_CURSO).
 *
 * Recepción en destino por número de despacho: teórica ("Recibir todo", `fn_recepcion_teorica`):
 * los manifiestos de esta sucursal quedan recibidos (piezas ARR) y los demás pasan a "Para
 * transbordo" (piezas HUB), que se agregan a otro despacho sin abrirse. Física (opcional): leer cada
 * contenedor y pieza (esperado / leído / diferencia; las no declaradas, SOBRANTE) y cerrar: lo no
 * leído queda FALTANTE (`fn_recepcion_fisica_cerrar`) y se crean las excepciones.
 */
class Despachos
{
    /** Manifiestos que todavía viajan (un contenedor o pieza no puede estar en dos). */
    public const MANIFIESTO_ACTIVO = ['ABIERTO', 'EMITIDO', 'EN_TRANSITO', 'EN_TRANSBORDO'];

    public function __construct(private AlmacenLog $almacen, private RedTramos $red) {}

    public function crear(array $d, User $user): Despacho
    {
        $itinerario = isset($d['itinerario_id']) ? Itinerario::findOrFail($d['itinerario_id']) : null;
        if ($itinerario && $itinerario->sucursal_origen_id !== (int) $d['sucursal_id']) {
            throw ValidationException::withMessages(['itinerario_id' => 'Ese tramo no sale de esta sucursal.']);
        }
        $destino = $itinerario?->sucursal_destino_id ?? ($d['sucursal_destino_id'] ?? null);
        if (! $destino || $destino === (int) $d['sucursal_id']) {
            throw ValidationException::withMessages(['sucursal_destino_id' => 'Indicá el tramo (itinerario) o la sucursal de destino.']);
        }
        $salida = Carbon::parse($d['salida_en'], RedTramos::ZONA);

        return Despacho::create([
            'transportista_id' => $d['transportista_id'] ?? $itinerario?->transportista_id, 'itinerario_id' => $itinerario?->id,
            'vehiculo_id' => $d['vehiculo_id'] ?? null, 'guia_transportista' => $d['guia_transportista'] ?? null,
            'sucursal_origen_id' => $d['sucursal_id'], 'sucursal_destino_id' => $destino,
            // Hora de La Paz sin zona: la base la lee en su zona.
            'salida_en' => $salida->format('Y-m-d H:i:s'),
            'llegada_estimada' => $itinerario ? $salida->copy()->addMinutes($itinerario->minutos_transito)->format('Y-m-d H:i:s') : null,
            'costo' => $d['costo'] ?? $itinerario?->costo ?? 0, 'descripcion' => $d['descripcion'] ?? null, 'created_by' => $user->id,
        ]);
    }

    /**
     * Agrega un contenedor (cerrado) o una pieza suelta leyendo su código.
     *
     * @return array{tipo: string, codigo: string, manifiesto: int}
     */
    public function agregar(Despacho $d, string $codigo, User $user, bool $forzar): array
    {
        $this->exigirAbierto($d);
        $s = $d->sucursal_origen_id;
        if ($c = $this->almacen->contenedorPorCodigo($codigo)) {
            if ($c->sucursal_origen_id !== $s) {
                throw ValidationException::withMessages(['codigo' => "El contenedor {$c->codigo} no salió de esta sucursal."]);
            }
            if ($c->estado === 'ABIERTO') {
                throw ValidationException::withMessages(['codigo' => "El contenedor {$c->codigo} está abierto: cerralo (precinto y peso) antes de despacharlo."]);
            }
            if ($c->estado !== 'CERRADO' || $this->itemActivo('contenedor_id', $c->id, $d)) {
                throw ValidationException::withMessages(['codigo' => "El contenedor {$c->codigo} ya está en un despacho."]);
            }
            $this->exigirCamino($d, $c->sucursal_destino_id, $forzar, "El contenedor {$c->codigo} va a ".$this->almacen->abreviatura($c->sucursal_destino_id));
            $m = $this->manifiesto($d, $c->sucursal_destino_id);
            ManifiestoItem::create(['manifiesto_id' => $m->id, 'contenedor_id' => $c->id]);
            $this->almacen->registrar($user, $s, 'CARGA_VEHICULO', $c->codigo, 'OK', null, null, null, "Despacho {$d->numero}", $c->id);

            return ['tipo' => 'CONTENEDOR', 'codigo' => $c->codigo, 'manifiesto' => $m->numero];
        }

        $pieza = Pieza::with('guia')->leida($codigo)->first();
        if (! $pieza) {
            throw ValidationException::withMessages(['codigo' => 'Código desconocido: no es un contenedor ni una pieza.']);
        }
        $pieza->exigirEtiqueta();
        if ($ajena = $this->almacen->motivoAjena($pieza, $s)) {
            throw ValidationException::withMessages(['codigo' => $ajena]);
        }
        if ($pieza->contenedor_id && in_array(Contenedor::whereKey($pieza->contenedor_id)->value('estado'), ['ABIERTO', 'CERRADO'], true)) {
            throw ValidationException::withMessages(['codigo' => 'La pieza va dentro del contenedor '.Contenedor::whereKey($pieza->contenedor_id)->value('codigo').': leé el contenedor.']);
        }
        if ($this->itemActivo('pieza_id', $pieza->id, $d)) {
            throw ValidationException::withMessages(['codigo' => 'La pieza ya está en un despacho.']);
        }
        $g = $pieza->guia;
        $proximo = $this->almacen->proximoNodo($g, $s);
        if ($proximo !== $d->sucursal_destino_id && ! $forzar) {
            $mensaje = 'Esta pieza va a '.$this->almacen->abreviatura($g->sucursal_destino_id)
                .($proximo && $proximo !== $g->sucursal_destino_id ? ' por el hub '.$this->almacen->abreviatura($proximo) : '').'; no corresponde a este despacho.';
            abort(response()->json(['message' => $mensaje, 'codigo' => 'NO_CORRESPONDE', 'errors' => ['codigo' => [$mensaje]]], 422));
        }
        $m = $this->manifiesto($d, $g->sucursal_destino_id);
        ManifiestoItem::create(['manifiesto_id' => $m->id, 'pieza_id' => $pieza->id]);
        $pieza->update(['ubicacion_id' => null]);
        $this->almacen->registrar($user, $s, 'CARGA_VEHICULO', $pieza->codigo, 'OK', null, $pieza, null, "Despacho {$d->numero}");

        return ['tipo' => 'PIEZA', 'codigo' => $pieza->codigo, 'manifiesto' => $m->numero];
    }

    public function quitar(Despacho $d, ManifiestoItem $item): void
    {
        $this->exigirAbierto($d);
        $m = $item->manifiesto;
        if (! $d->manifiestos()->whereKey($m->id)->exists() || $m->estado === 'EN_TRANSBORDO') {
            throw ValidationException::withMessages(['item' => 'Ese ítem no se puede quitar de este despacho.']);
        }
        DB::transaction(function () use ($item, $m, $d) {
            $item->delete();
            if (! $m->items()->exists()) {
                $d->manifiestos()->detach($m->id);
                $m->delete();
            }
        });
    }

    /** Transbordo: un manifiesto que llegó a esta sucursal sigue en otro despacho, sin abrirse. */
    public function agregarManifiesto(Despacho $d, Manifiesto $m): void
    {
        $this->exigirAbierto($d);
        $ultimo = $m->despachos()->orderByPivot('orden', 'desc')->first();
        if ($m->estado !== 'EN_TRANSBORDO' || $ultimo?->sucursal_destino_id !== $d->sucursal_origen_id) {
            throw ValidationException::withMessages(['manifiesto_id' => "El manifiesto {$m->numero} no está para transbordo en esta sucursal."]);
        }
        $this->exigirCamino($d, $m->sucursal_destino_id, false, "El manifiesto {$m->numero} va a ".$this->almacen->abreviatura($m->sucursal_destino_id));
        $d->manifiestos()->attach($m->id, ['orden' => (int) DB::table('despacho_manifiesto')->where('manifiesto_id', $m->id)->max('orden') + 1]);
    }

    /** Emitir los manifiestos: quién los recibe (chofer, transportista) y su firma. */
    public function emitir(Despacho $d, User $user, ?string $entregadoA, ?string $firmaPath): void
    {
        $this->exigirAbierto($d);
        $manifiestos = $this->manifiestosPropios($d);
        if ($manifiestos->isEmpty() && ! $d->manifiestos()->exists()) {
            throw ValidationException::withMessages(['despacho' => 'El despacho está vacío: leé contenedores o piezas.']);
        }
        foreach ($manifiestos as $m) {
            $m->update(['estado' => 'EMITIDO', 'emitido_en' => now()->format('Y-m-d H:i:s'), 'emitido_por' => $user->id,
                'entregado_a' => $entregadoA, 'firma_url' => $firmaPath ?? $m->firma_url]);
        }
    }

    /**
     * Salida: el despacho queda en tránsito. Cada pieza (suelta o dentro de un contenedor) recibe el
     * evento DES y su tramo desde esta sucursal pasa a EN_CURSO con este despacho.
     */
    public function salida(Despacho $d, User $user): void
    {
        $this->exigirAbierto($d);
        if (! $d->manifiestos()->exists()) {
            throw ValidationException::withMessages(['despacho' => 'El despacho está vacío: leé contenedores o piezas.']);
        }
        // Modo simplificado: el conteo de bultos al entregar al transportista no se puede omitir.
        if (ModoSimplificado::simplificada($d->sucursal_origen_id)
            && ! DB::table('conteo_bultos')->where('traspaso', 'DESPACHO')->where('referencia_id', $d->id)->where('momento', 'SALIDA')->exists()) {
            abort(response()->json(['message' => 'Contá los bultos que entregás al transportista ("Entrego N bultos") antes de la salida.',
                'codigo' => 'FALTA_CONTEO', 'errors' => ['despacho' => ['Falta el conteo de bultos.']]], 422));
        }
        if ($this->manifiestosPropios($d)->contains(fn ($m) => $m->estado === 'ABIERTO')) {
            $this->emitir($d, $user, null, null);
        }
        // Interlínea: si el transportista es una aerolínea de la plataforma, emite la AWB del otro lado
        // (o rechaza la salida si no hay convenio aprobado). Fuera de la transacción: es otra base.
        $interlinea = app(Interlinea::class)->despachar($d);
        DB::transaction(function () use ($d, $user, $interlinea) {
            if ($interlinea) {
                $d->update(['interlinea_awb' => $interlinea['awb'], 'interlinea_guia_id' => $interlinea['guia_id']]);
            }
            $piezas = $this->piezas($d);
            foreach ($piezas as $p) {
                $this->almacen->evento($p, 'DES', $d->sucursal_origen_id, $user, "Despacho {$d->numero} a ".$this->almacen->abreviatura($d->sucursal_destino_id));
            }
            GuiaTramo::whereIn('guia_id', $piezas->pluck('guia_id')->unique())->where('sucursal_desde_id', $d->sucursal_origen_id)->where('estado', 'PLANIFICADO')
                ->update(['estado' => 'EN_CURSO', 'despacho_id' => $d->id, 'salida_real' => now()->format('Y-m-d H:i:s')]);
            Contenedor::whereIn('id', $this->items($d)->whereNotNull('contenedor_id')->pluck('contenedor_id'))->update(['estado' => 'DESPACHADO']);
            Manifiesto::whereIn('id', $d->manifiestos()->pluck('manifiesto.id'))->update(['estado' => 'EN_TRANSITO']);
            $d->update(['estado' => 'EN_TRANSITO']);
        });
    }

    /**
     * Recepción ("Recibir todo"): llegó todo lo que salió. Piezas de los manifiestos de esta sucursal:
     * ARR; las que siguen (transbordo): HUB. Tramos COMPLETADO y contenedores RECIBIDO.
     *
     * Modo TEORICA (se acepta lo declarado), ALEATORIA (además, una muestra al azar a verificar por
     * los últimos dígitos) o FISICA (hay que contar uno a uno y cerrar). En una sucursal simplificada
     * la teórica pasa a ALEATORIA y antes hay que contar los bultos; con recepción física obligatoria
     * (escalamiento) solo se acepta FISICA.
     */
    public function recibirTodo(Despacho $d, User $user, ?string $modo = null): string
    {
        if ($d->estado !== 'EN_TRANSITO') {
            throw ValidationException::withMessages(['numero' => $d->recepcion_teorica_en ? "El despacho {$d->numero} ya fue recibido." : "El despacho {$d->numero} todavía no salió."]);
        }
        $simplificada = ModoSimplificado::simplificada($d->sucursal_destino_id);
        $modo ??= $simplificada ? 'ALEATORIA' : 'TEORICA';
        if ($simplificada && $modo === 'TEORICA') {
            $modo = 'ALEATORIA';
        }
        if ($modo !== 'FISICA' && ($hasta = ModoSimplificado::fisicaHasta($d->sucursal_destino_id))) {
            $mensaje = 'Por diferencias recientes, esta sucursal debe recibir uno a uno hasta el '.date('d/m/Y', strtotime($hasta)).'.';
            abort(response()->json(['message' => $mensaje, 'codigo' => 'RECEPCION_FISICA_OBLIGATORIA', 'errors' => ['modo' => [$mensaje]]], 422));
        }
        if ($simplificada && ! DB::table('conteo_bultos')->where('traspaso', 'DESPACHO')->where('referencia_id', $d->id)->where('momento', 'LLEGADA')->exists()) {
            abort(response()->json(['message' => 'Contá los bultos que recibís ("Recibo N bultos") antes de recibir el despacho.',
                'codigo' => 'FALTA_CONTEO', 'errors' => ['numero' => ['Falta el conteo de bultos.']]], 422));
        }
        DB::transaction(function () use ($d, $user, $modo) {
            $d->update(['recepcion_modo' => $modo]);
            $d->recepcionTeorica($user->id);
            // Arribada a su ciudad destino (ARR) o de paso por un hub (HUB), según la guía de cada pieza.
            foreach ($this->piezas($d) as $p) {
                $estado = $p->guia->sucursal_destino_id === $d->sucursal_destino_id ? 'ARR' : 'HUB';
                $this->almacen->evento($p, $estado, $d->sucursal_destino_id, $user, "Recibida del despacho {$d->numero}");
            }
            GuiaTramo::where('despacho_id', $d->id)->where('estado', 'EN_CURSO')->update(['estado' => 'COMPLETADO', 'llegada_real' => now()->format('Y-m-d H:i:s')]);
            Contenedor::whereIn('id', $this->items($d)->whereNotNull('contenedor_id')->pluck('contenedor_id'))->where('estado', 'DESPACHADO')->update(['estado' => 'RECIBIDO']);
        });
        if ($modo === 'ALEATORIA') {
            app(ModoSimplificado::class)->elegirMuestra($d);
        }

        return $modo;
    }

    /**
     * Recepción física: una lectura (contenedor o pieza suelta).
     *
     * @return array{resultado: string, mensaje: string}
     */
    public function leerRecepcion(Despacho $d, string $codigo, User $user): array
    {
        if (! $d->recepcion_teorica_en || $d->recepcion_fisica_en) {
            throw ValidationException::withMessages(['numero' => $d->recepcion_fisica_en ? 'La recepción física ya se cerró.' : 'Primero hacé la recepción teórica ("Recibir todo").']);
        }
        $c = $this->almacen->contenedorPorCodigo($codigo);
        $pieza = $c ? null : Pieza::with('guia')->leida($codigo)->first();
        if (! $c && ! $pieza) {
            return ['resultado' => 'DESCONOCIDA', 'mensaje' => 'Código desconocido: si el bulto no tiene guía en el sistema, registralo como "Bulto sin guía" (LOG-21).',
                'accion' => 'BULTO_SIN_GUIA'];
        }
        $item = $this->items($d)->where($c ? 'contenedor_id' : 'pieza_id', $c?->id ?? $pieza->id)->first();
        if (! $item && $pieza?->contenedor_id && $this->items($d)->where('contenedor_id', $pieza->contenedor_id)->exists()) {
            return ['resultado' => 'EN_CONTENEDOR', 'mensaje' => 'Viaja dentro del contenedor '.Contenedor::whereKey($pieza->contenedor_id)->value('codigo').': leé el contenedor.'];
        }
        if ($item && $item->recibido_fisico_en) {
            return ['resultado' => 'DUPLICADA', 'mensaje' => 'Ya la leíste.'];
        }
        $ahora = now()->format('Y-m-d H:i:s');
        if ($item) {
            $item->update(['estado' => 'RECIBIDO', 'recibido_fisico_en' => $ahora, 'recibido_fisico_por' => $user->id]);
            $this->almacen->registrar($user, $d->sucursal_destino_id, 'DESCARGA_VEHICULO', $codigo, 'OK', null, $pieza, null, "Despacho {$d->numero}", $c?->id);

            return ['resultado' => 'OK', 'mensaje' => 'Recibido.'];
        }
        // No declarada: sobrante (en el manifiesto de su destino, o el primero del despacho).
        $destino = $c?->sucursal_destino_id ?? $pieza->guia->sucursal_destino_id;
        $m = $d->manifiestos()->where('manifiesto.sucursal_destino_id', $destino)->first() ?? $d->manifiestos()->first();
        ManifiestoItem::create(['manifiesto_id' => $m->id, 'contenedor_id' => $c?->id, 'pieza_id' => $pieza?->id, 'estado' => 'SOBRANTE',
            'recibido_fisico_en' => $ahora, 'recibido_fisico_por' => $user->id]);
        $this->almacen->registrar($user, $d->sucursal_destino_id, 'DESCARGA_VEHICULO', $codigo, 'AJENA', null, $pieza, null, "Sobrante en el despacho {$d->numero}", $c?->id);

        return ['resultado' => 'SOBRANTE', 'mensaje' => 'No estaba declarada en este despacho: queda como sobrante.'];
    }

    /** Cierra la recepción física: lo no leído queda FALTANTE y se crean las excepciones. */
    public function cerrarRecepcion(Despacho $d, User $user): int
    {
        if (! $d->recepcion_teorica_en || $d->recepcion_fisica_en) {
            throw ValidationException::withMessages(['numero' => $d->recepcion_fisica_en ? 'La recepción física ya se cerró.' : 'Primero hacé la recepción teórica ("Recibir todo").']);
        }
        $faltantes = $d->cerrarRecepcionFisica($user->id);
        app(MotorExcepciones::class)->evaluar(['FALTANTE_MANIFIESTO', 'SOBRANTE']);

        return $faltantes;
    }

    /** Control de la recepción física: esperado, leído, diferencia, sobrantes y pendientes. */
    public function control(Despacho $d): array
    {
        $items = $this->items($d)->with(['contenedor:id,codigo', 'pieza:id,codigo'])->get();
        $declarados = $items->where('estado', '<>', 'SOBRANTE');
        $leidos = $declarados->whereNotNull('recibido_fisico_en')->count();
        $codigo = fn ($i) => $i->contenedor?->codigo ?? $i->pieza?->codigo;

        return [
            'esperado' => $declarados->count(), 'leido' => $leidos, 'diferencia' => $declarados->count() - $leidos,
            'sobrantes' => $items->where('estado', 'SOBRANTE')->map($codigo)->values()->all(),
            'faltantes' => $items->where('estado', 'FALTANTE')->map($codigo)->values()->all(),
            'pendientes' => $declarados->whereNull('recibido_fisico_en')->where('estado', '<>', 'FALTANTE')->map($codigo)->values()->all(),
        ];
    }

    /** Desconsolidar en destino: las piezas salen del contenedor al almacén (ALD / HUB). */
    public function desconsolidar(Contenedor $c, User $user): int
    {
        if ($c->estado !== 'RECIBIDO') {
            throw ValidationException::withMessages(['contenedor' => "El contenedor {$c->codigo} no está recibido en esta sucursal."]);
        }
        $piezas = Pieza::with('guia')->where('contenedor_id', $c->id)->get();
        DB::transaction(function () use ($c, $user, $piezas) {
            foreach ($piezas as $p) {
                DB::table('contenedor_pieza')->where('contenedor_id', $c->id)->where('pieza_id', $p->id)->update(['retirada_en' => now()->format('Y-m-d H:i:s')]);
                $p->update(['contenedor_id' => null]);
                $this->almacen->registrar($user, $c->sucursal_destino_id, 'DESCONSOLIDACION', $p->codigo, 'OK', null, $p, null, "Desconsolidada de {$c->codigo}", $c->id);
                $this->almacen->evento($p, $this->almacen->estadoEnAlmacen($p->guia, $c->sucursal_destino_id), $c->sucursal_destino_id, $user, "Desconsolidada de {$c->codigo}");
            }
            $c->update(['estado' => 'DESCONSOLIDADO']);
        });

        return $piezas->count();
    }

    /** Próximo despacho sugerido desde `$desde` hacia el destino de un manifiesto: tramo y salida. */
    public function sugerencia(int $desde, int $destino): ?array
    {
        $camino = GuiaTramo::planificar($desde, $destino);
        if (! $camino) {
            return null;
        }
        $i = Itinerario::with('transportista:id,nombre')->find($camino[0]->itinerario_id);
        $salida = $i ? $this->red->proximaSalida($i, now()->setTimezone(RedTramos::ZONA)) : null;
        $abierto = Despacho::where('sucursal_origen_id', $desde)->where('sucursal_destino_id', $camino[0]->sucursal_hasta_id)->where('estado', 'ABIERTO')
            ->orderBy('salida_en')->first(['id', 'numero']);

        return [
            'proximo_destino' => $this->almacen->abreviatura($camino[0]->sucursal_hasta_id), 'itinerario_id' => $i?->id, 'transportista' => $i?->transportista?->nombre,
            'salida' => $salida?->format('Y-m-d H:i'),
            /** Un despacho abierto hacia ese próximo destino, si ya hay. */
            'despacho_abierto' => $abierto ? ['id' => $abierto->id, 'numero' => $abierto->numero] : null,
        ];
    }

    /** Piezas del despacho (sueltas y dentro de sus contenedores), opcionalmente de un manifiesto. */
    public function piezas(Despacho $d, ?int $manifiestoId = null): Collection
    {
        $items = $this->items($d)->when($manifiestoId, fn ($q) => $q->where('manifiesto_item.manifiesto_id', $manifiestoId))->where('manifiesto_item.estado', '<>', 'SOBRANTE');
        $sueltas = (clone $items)->whereNotNull('pieza_id')->pluck('pieza_id');
        $contenedores = (clone $items)->whereNotNull('contenedor_id')->pluck('contenedor_id');

        return Pieza::with('guia')->whereIn('id', $sueltas)->orWhereIn('contenedor_id', $contenedores)->get();
    }

    public function items(Despacho $d)
    {
        return ManifiestoItem::query()->whereIn('manifiesto_item.manifiesto_id', $d->manifiestos()->pluck('manifiesto.id'));
    }

    /** Manifiestos que nacieron en este despacho (no los de transbordo). */
    public function manifiestosPropios(Despacho $d): Collection
    {
        return $d->manifiestos()->wherePivot('orden', 1)->where('manifiesto.sucursal_origen_id', $d->sucursal_origen_id)->get();
    }

    public function manifiesto(Despacho $d, int $destino): Manifiesto
    {
        $m = $this->manifiestosPropios($d)->firstWhere('sucursal_destino_id', $destino);
        if (! $m) {
            $m = Manifiesto::create(['sucursal_origen_id' => $d->sucursal_origen_id, 'sucursal_destino_id' => $destino]);
            $d->manifiestos()->attach($m->id, ['orden' => 1]);
        }

        return $m;
    }

    private function itemActivo(string $col, int|string $id, Despacho $d): bool
    {
        return ManifiestoItem::where($col, $id)->where('estado', '<>', 'SOBRANTE')
            ->whereHas('manifiesto', fn ($q) => $q->whereIn('estado', self::MANIFIESTO_ACTIVO))->exists();
    }

    /** El destino tiene que ser el del despacho o estar más allá de él en la red. */
    private function exigirCamino(Despacho $d, int $destino, bool $forzar, string $texto): void
    {
        if ($forzar || $destino === $d->sucursal_destino_id) {
            return;
        }
        $camino = GuiaTramo::planificar($d->sucursal_origen_id, $destino);
        if (($camino[0]->sucursal_hasta_id ?? null) !== $d->sucursal_destino_id) {
            $mensaje = "{$texto}; no corresponde a este despacho.";
            abort(response()->json(['message' => $mensaje, 'codigo' => 'NO_CORRESPONDE', 'errors' => ['codigo' => [$mensaje]]], 422));
        }
    }

    private function exigirAbierto(Despacho $d): void
    {
        if ($d->estado !== 'ABIERTO') {
            throw ValidationException::withMessages(['despacho' => "El despacho {$d->numero} ya salió."]);
        }
    }
}
