<?php

namespace App\Support\Log;

use App\Models\Excepcion;
use App\Models\Jornada;
use App\Models\Lectura;
use App\Models\Pieza;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Calendario\Calendario;
use App\Support\Mensajero\CierreJornada;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Minidespachos: el traspaso de correspondencia entre la oficina y un mensajero.
 *
 * - LOG-18 Armado (REPARTO): el día anterior la oficina lee pieza por pieza lo que cada mensajero
 *   llevará en su ruta (verde si es de esa ruta; ámbar "Va al minidespacho de Luis Choque" si es de
 *   otra), con peso y volumen frente a la capacidad del vehículo, y lo marca "Listo" e imprime.
 * - LOG-19 Recepción de mensajeros (RECOLECCION): en la playa de descarga la oficina recibe lo que
 *   el mensajero armó al cerrar la jornada, teórica ("Recibir todo") o física (lectura una a una);
 *   puede observar piezas y buscar por los dígitos las que no se pueden escanear. Al cerrar, lo
 *   recibido pasa al almacén y lo que falta queda como excepción.
 *
 * La recepción del REPARTO por el mensajero (MSG-05) y el armado de la RECOLECCION (MSG-16) están en
 * `CargaVehiculo` y `CierreJornada`.
 */
class Minidespachos
{
    public function __construct(private AlmacenLog $almacen) {}

    public static function codigo(object $m): string
    {
        return substr((string) $m->fecha, 0, 4).'-'.str_pad((string) $m->numero, 6, '0', STR_PAD_LEFT);
    }

    public function obtener(int $id, ?string $tipo = null): object
    {
        $m = DB::table('minidespacho')->find($id) ?? abort(404);
        abort_if($tipo && $m->tipo !== $tipo, 404);

        return $m;
    }

    // ---- REPARTO ---------------------------------------------------------------------------

    /** Piezas de las entregas pendientes de una ruta. */
    public function esperadasRuta(int $rutaId): Collection
    {
        return Pieza::with('guia:id,numero,destinatario,monto_cod,modalidad_pago,importe_total')
            ->whereIn('guia_id', Tarea::where('ruta_id', $rutaId)->where('tipo', 'ENTREGA')->whereIn('estado', ['PENDIENTE', 'ASIGNADA'])->select('guia_id'))
            ->orderBy('codigo')->get();
    }

    /** El minidespacho de reparto de una ruta (lo crea en preparación si no existe). */
    public function deRuta(Ruta $ruta): object
    {
        $m = DB::table('minidespacho')->where('ruta_id', $ruta->id)->where('tipo', 'REPARTO')->where('estado', '<>', 'ANULADO')->first();
        if ($m) {
            return $m;
        }
        $zona = DB::table('tarea')->join('guia', 'guia.id', '=', 'tarea.guia_id')->join('direccion', 'direccion.id', '=', 'guia.direccion_entrega_id')
            ->where('tarea.ruta_id', $ruta->id)->whereNotNull('direccion.zona_reparto_id')
            ->groupBy('direccion.zona_reparto_id')->orderByRaw('count(*) desc')->value('direccion.zona_reparto_id');
        $id = DB::table('minidespacho')->insertGetId(['tipo' => 'REPARTO', 'sucursal_id' => $ruta->sucursal_id ?? DB::table('jornada')->where('id', $ruta->jornada_id)->value('sucursal_id'),
            'user_id' => $ruta->user_id, 'vehiculo_id' => $ruta->vehiculo_id, 'zona_id' => $zona, 'ruta_id' => $ruta->id, 'jornada_id' => $ruta->jornada_id,
            'fecha' => $ruta->fecha->toDateString(), 'created_at' => now()->format('Y-m-d H:i:s')]);

        return DB::table('minidespacho')->find($id);
    }

    /** LOG-18: los minidespachos de reparto de un día (una fila por ruta, armado o no). */
    public function lista(int $sucursalId, string $fecha): Collection
    {
        return Ruta::where('sucursal_id', $sucursalId)->whereDate('fecha', $fecha)->orderBy('id')->get()->map(function (Ruta $r) {
            $m = DB::table('minidespacho')->where('ruta_id', $r->id)->where('tipo', 'REPARTO')->where('estado', '<>', 'ANULADO')->first();

            return ['ruta_id' => $r->id, 'mensajero' => DB::table('users')->where('id', $r->user_id)->value('name'),
                'publicada' => (bool) $r->publicada_en, 'minidespacho' => $m ? $this->json($m) : null,
                'paradas' => Tarea::where('ruta_id', $r->id)->where('tipo', 'ENTREGA')->whereIn('estado', ['PENDIENTE', 'ASIGNADA'])->count(),
                'piezas_ruta' => $this->esperadasRuta($r->id)->count()];
        });
    }

    /** LOG-18: una pieza leída al armar. */
    public function armar(object $m, string $codigo, User $u): array
    {
        in_array($m->estado, ['EN_PREPARACION', 'LISTO'], true) && ! $m->recibido_en
            ?: throw ValidationException::withMessages(['minidespacho' => 'El minidespacho ya lo recibió el mensajero.']);
        $pieza = Pieza::leida(trim($codigo))->first();
        Pieza::exigirNoRetenida($pieza?->guia_id);
        $esDeRuta = $pieza && $this->esperadasRuta($m->ruta_id)->contains('id', $pieza->id);
        $ya = $pieza && DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('pieza_id', $pieza->id)->exists();
        $otra = $pieza && ! $esDeRuta ? DB::table('tarea')->join('ruta', 'ruta.id', '=', 'tarea.ruta_id')->join('users', 'users.id', '=', 'ruta.user_id')
            ->where('tarea.guia_id', $pieza->guia_id)->where('tarea.tipo', 'ENTREGA')->whereIn('tarea.estado', ['PENDIENTE', 'ASIGNADA'])
            ->whereDate('ruta.fecha', $m->fecha)->first(['ruta.id', 'users.name']) : null;
        [$resultado, $mensaje] = match (true) {
            ! $pieza => ['DESCONOCIDA', 'Código desconocido.'],
            $ya => ['DUPLICADA', 'Ya está en este minidespacho.'],
            $esDeRuta => ['OK', 'Agregada.'],
            (bool) $otra => ['AJENA', "Va al minidespacho de {$otra->name}."],
            default => ['AJENA', 'No es de ninguna ruta de este día.'],
        };
        DB::transaction(function () use ($m, $pieza, $u, $codigo, $resultado) {
            Lectura::create(['tipo' => 'CARGA_VEHICULO', 'pieza_id' => $pieza?->id, 'ruta_id' => $m->ruta_id, 'minidespacho_id' => $m->id, 'user_id' => $u->id,
                'codigo_leido' => mb_substr(trim($codigo), 0, 40), 'resultado' => $resultado, 'leido_en' => now()->format('Y-m-d H:i:s'), 'sucursal_id' => $m->sucursal_id]);
            if ($resultado === 'OK') {
                DB::table('minidespacho_item')->insert(['minidespacho_id' => $m->id, 'pieza_id' => $pieza->id, 'agregado_en' => now()->format('Y-m-d H:i:s')]);
            }
        });

        return ['resultado' => $resultado, 'mensaje' => $mensaje, 'pieza' => $pieza?->codigo, 'ubicacion_sugerida' => $resultado === 'OK' ? $this->ubicacionReparto($m->sucursal_id) : null];
    }

    public function quitar(object $m, string $piezaId): void
    {
        ! $m->recibido_en ?: throw ValidationException::withMessages(['minidespacho' => 'El minidespacho ya lo recibió el mensajero.']);
        DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('pieza_id', $piezaId)->delete();
        if ($m->estado === 'LISTO') {
            DB::table('minidespacho')->where('id', $m->id)->update(['estado' => 'EN_PREPARACION']);
        }
    }

    /** "Marcar listo": las piezas quedan en la zona de reparto esperando al mensajero. */
    public function listo(object $m, User $u): object
    {
        $m->estado === 'EN_PREPARACION' ?: throw ValidationException::withMessages(['minidespacho' => 'Solo se marca listo un minidespacho en preparación.']);
        DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->exists() ?: throw ValidationException::withMessages(['minidespacho' => 'El minidespacho no tiene piezas.']);
        DB::table('minidespacho')->where('id', $m->id)->update(['estado' => 'LISTO', 'preparado_por' => $u->id, 'preparado_en' => now()->format('Y-m-d H:i:s')]);

        return $this->obtener($m->id);
    }

    // ---- RECOLECCION (LOG-19) --------------------------------------------------------------

    /** LOG-19: por recibir (listos) y los recibidos del día. */
    public function porRecibir(int $sucursalId, string $fecha): Collection
    {
        return DB::table('minidespacho')->where('tipo', 'RECOLECCION')->where('sucursal_id', $sucursalId)
            ->where(fn ($q) => $q->where('estado', 'LISTO')->orWhere(fn ($w) => $w->whereIn('estado', ['RECIBIDO', 'CON_DIFERENCIAS'])->where('fecha', $fecha)))
            ->orderByRaw("estado = 'LISTO' desc")->orderBy('id')->get()->map(fn ($m) => $this->json($m));
    }

    /** "Recibir todo": se acepta lo declarado; las piezas pasan al almacén. */
    public function recibirTodo(object $m, User $u): object
    {
        $this->exigirPorRecibir($m);
        app(ModoSimplificado::class)->exigirAntesDeRecibir($m, true);
        DB::transaction(function () use ($m, $u) {
            foreach ($this->piezas($m, ['INCLUIDO']) as $p) {
                $this->almacen->evento($p, $this->almacen->estadoEnAlmacen($p->guia, $m->sucursal_id), $m->sucursal_id, $u, 'Recibida del mensajero (minidespacho '.self::codigo($m).')');
            }
            DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('estado', 'INCLUIDO')->update(['estado' => 'RECIBIDO_TEORICO']);
            DB::table('minidespacho')->where('id', $m->id)->update(['estado' => 'RECIBIDO', 'modo_recepcion' => 'TEORICA', 'recibido_por' => $u->id, 'recibido_en' => now()->format('Y-m-d H:i:s')]);
        });

        return $this->obtener($m->id);
    }

    /**
     * Recepción física: una pieza leída (o confirmada por sus dígitos con `pieza_id`). Una pieza del
     * mensajero de ese día que no estaba en el minidespacho (no se pudo escanear) se suma.
     */
    public function recibir(object $m, ?string $codigo, ?string $piezaId, User $u): array
    {
        $this->exigirPorRecibir($m);
        $pieza = $piezaId ? Pieza::with('guia')->find($piezaId) : Pieza::with('guia')->leida(trim((string) $codigo))->first();
        $item = $pieza ? DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('pieza_id', $pieza->id)->first() : null;
        $delDia = $pieza && ! $item && $this->delMensajero($m)->contains('id', $pieza->id);
        $resultado = match (true) {
            ! $pieza => 'DESCONOCIDA',
            $item && $item->leido_en !== null => 'DUPLICADA',
            $item !== null || $delDia => 'OK',
            default => 'AJENA',
        };
        DB::transaction(function () use ($m, $pieza, $u, $codigo, $resultado) {
            Lectura::create(['tipo' => 'DESCARGA_VEHICULO', 'pieza_id' => $pieza?->id, 'minidespacho_id' => $m->id, 'user_id' => $u->id,
                'codigo_leido' => mb_substr(trim((string) ($codigo ?? $pieza?->codigo)), 0, 40), 'resultado' => $resultado, 'leido_en' => now()->format('Y-m-d H:i:s'), 'sucursal_id' => $m->sucursal_id]);
            if ($resultado === 'OK') {
                DB::table('minidespacho_item')->upsert([['minidespacho_id' => $m->id, 'pieza_id' => $pieza->id, 'estado' => 'RECIBIDO', 'leido_en' => now()->format('Y-m-d H:i:s')]],
                    ['minidespacho_id', 'pieza_id'], ['estado', 'leido_en']);
                DB::table('minidespacho')->where('id', $m->id)->update(['modo_recepcion' => 'FISICA']);
                $this->almacen->evento($pieza, $this->almacen->estadoEnAlmacen($pieza->guia, $m->sucursal_id), $m->sucursal_id, $u, 'Recibida del mensajero (minidespacho '.self::codigo($m).')');
            }
        });

        return ['resultado' => $resultado, 'pieza' => $pieza?->codigo, 'mensaje' => match ($resultado) {
            'OK' => 'OK', 'DUPLICADA' => 'Ya leída', 'AJENA' => 'No es de este mensajero', default => 'Código desconocido',
        }, 'etiqueta' => $pieza?->etiqueta_estado];
    }

    /** "Observar": la observación del operador sobre una pieza del minidespacho (pasa a LOG-17). */
    public function observar(object $m, string $piezaId, string $texto, User $u, string $tipo = 'OTRO'): void
    {
        DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('pieza_id', $piezaId)->exists()
            ?: throw ValidationException::withMessages(['pieza_id' => 'Esa pieza no está en el minidespacho.']);
        DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('pieza_id', $piezaId)->update(['observacion' => $texto, 'observado_por' => $u->id]);
        app(Observaciones::class)->crear(Pieza::findOrFail($piezaId), 'LOG', $tipo, $texto, null, $u, $m->id);
    }

    /**
     * "Escribir número": con 3 o más dígitos, las piezas de ese mensajero en ese día que coinciden
     * (número de guía, con o sin dígito verificador, o sticker del kit), con foto, remitente y destinatario.
     */
    public function buscar(object $m, string $digitos): Collection
    {
        $d = preg_replace('/\D/', '', $digitos);
        if (strlen($d) < 3) {
            throw ValidationException::withMessages(['digitos' => 'Escribí al menos 3 dígitos.']);
        }

        return $this->delMensajero($m)->filter(fn (Pieza $p) => str_ends_with((string) $p->guia->numero, $d)
            || str_ends_with($p->guia->numero.($p->guia->digito_verif ?? $p->guia->numero % 7), $d) || str_contains((string) $p->etiqueta_codigo, $d))
            ->map(function (Pieza $p) {
                $em = DB::table('etiqueta_manual')->where('pieza_id', $p->id)->orderByDesc('id')->first();

                return ['pieza_id' => $p->id, 'codigo' => $p->codigo, 'guia' => $p->guia->numero, 'remitente' => $p->guia->remitente['nombre'] ?? null,
                    'destinatario' => $p->guia->destinatario['nombre'] ?? null, 'etiqueta' => $p->etiqueta_estado, 'numero_escrito' => $em?->texto_escrito,
                    'foto_url' => $em ? url("/api/log/etiquetas-manuales/{$em->id}/foto") : null];
            })->values();
    }

    /** "Cerrar recepción": lo no leído queda faltante (excepción); el efectivo sigue pendiente en ADM-11. */
    public function cerrar(object $m, User $u): object
    {
        $this->exigirPorRecibir($m);
        DB::transaction(function () use ($m, $u) {
            $faltan = $this->piezas($m, ['INCLUIDO']);
            foreach ($faltan as $p) {
                Excepcion::create(['tipo' => 'SIN_LECTURA', 'severidad' => 'ALTA', 'guia_id' => $p->guia_id, 'pieza_id' => $p->id, 'sucursal_id' => $m->sucursal_id,
                    'estado' => 'ABIERTA', 'detectada_en' => now(), 'detalle' => "Pieza {$p->codigo}: no llegó en el minidespacho de recolección ".self::codigo($m).'.']);
            }
            DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('estado', 'INCLUIDO')->update(['estado' => 'FALTANTE', 'motivo' => 'NO_LLEGO']);
            DB::table('minidespacho')->where('id', $m->id)->update(['estado' => $faltan->isEmpty() ? 'RECIBIDO' : 'CON_DIFERENCIAS', 'modo_recepcion' => 'FISICA',
                'recibido_por' => $u->id, 'recibido_en' => now()->format('Y-m-d H:i:s')]);
        });

        return $this->obtener($m->id);
    }

    // ---- Consulta --------------------------------------------------------------------------

    public function json(object $m, bool $detalle = false): array
    {
        $items = DB::table('minidespacho_item as i')->join('pieza', 'pieza.id', '=', 'i.pieza_id')->join('guia', 'guia.id', '=', 'pieza.guia_id')
            ->where('i.minidespacho_id', $m->id)->orderBy('pieza.codigo')
            ->selectRaw("exists (select 1 from observacion_envio o where o.pieza_id = i.pieza_id and o.estado = 'ABIERTA') as observada")
            ->addSelect(['i.*', 'pieza.codigo', 'pieza.estado as pieza_estado', 'pieza.peso_kg', 'pieza.largo_cm', 'pieza.ancho_cm', 'pieza.alto_cm', 'pieza.tipo_envio', 'guia.numero', 'guia.id as guia_id', 'guia.destinatario'])->get();
        $vehiculo = $m->vehiculo_id ? DB::table('vehiculo')->where('id', $m->vehiculo_id)->first(['placa', 'capacidad_kg', 'capacidad_m3']) : null;
        $peso = round((float) $items->sum('peso_kg'), 2);
        $volumen = round((float) $items->sum(fn ($i) => $i->largo_cm && $i->ancho_cm && $i->alto_cm ? $i->largo_cm * $i->ancho_cm * $i->alto_cm / 1000000 : 0), 3);
        $arqueo = $m->arqueo_id ? DB::table('arqueo')->where('id', $m->arqueo_id)->first(['importe_entregado', 'importe_esperado', 'estado']) : null;

        return [
            'id' => $m->id, 'numero' => (int) $m->numero, 'codigo' => self::codigo($m), 'tipo' => $m->tipo, 'fecha' => substr((string) $m->fecha, 0, 10),
            'estado' => $m->estado, 'mensajero' => DB::table('users')->where('id', $m->user_id)->value('name'), 'ruta_id' => $m->ruta_id,
            'vehiculo' => $vehiculo?->placa, 'zona' => $m->zona_id ? DB::table('zona_reparto')->where('id', $m->zona_id)->value('nombre') : null,
            'paradas' => $items->unique('guia_id')->count(), 'piezas' => $items->count(),
            'peso_kg' => $peso, 'volumen_m3' => $volumen,
            /** Peso y volumen frente a la capacidad del vehículo (0 a 1), para la barra. */
            'ocupacion' => $vehiculo ? ['peso' => round($peso / max(0.01, (float) $vehiculo->capacidad_kg), 3), 'volumen' => round($volumen / max(0.001, (float) $vehiculo->capacidad_m3), 3)] : null,
            'recepcion' => ['modo' => $m->modo_recepcion, 'recibido_en' => $m->recibido_en ? Calendario::local($m->recibido_en) : null,
                'recibido_por' => $m->recibido_por ? DB::table('users')->where('id', $m->recibido_por)->value('name') : null,
                'leidas' => $items->whereNotNull('leido_en')->count(), 'faltantes' => $items->where('estado', 'FALTANTE')->count()],
            'preparado_en' => $m->preparado_en ? Calendario::local($m->preparado_en) : null,
            /** Conteo de bultos: esperado y lo contado al entregar y al recibir. */
            'bultos' => app(ModoSimplificado::class)->bultosMinidespacho($m),
            ...($m->tipo === 'RECOLECCION' ? ['resumen' => [
                'recogidas' => $items->where('pieza_estado', 'REC')->count(), 'devueltas' => $items->where('pieza_estado', '<>', 'REC')->count(),
                'observadas' => $items->filter(fn ($i) => $i->observacion !== null || $i->observada)->count(),
                /** Lo que el mensajero declaró entregar; queda pendiente de confirmación en ADM-11. */
                'efectivo_declarado' => $arqueo ? (float) $arqueo->importe_entregado : null, 'efectivo_estado' => $arqueo?->estado,
            ]] : []),
            ...($detalle ? ['items' => $items->map(fn ($i) => ['pieza_id' => $i->pieza_id, 'codigo' => $i->codigo, 'guia' => $i->numero,
                'destinatario' => json_decode($i->destinatario, true)['nombre'] ?? null, 'tipo_envio' => $i->tipo_envio, 'estado' => $i->estado,
                'en_muestra' => (bool) $i->en_muestra, 'leida' => $i->leido_en !== null, 'motivo' => $i->motivo, 'observacion' => $i->observacion, 'observada' => (bool) $i->observada || $i->observacion !== null])->values()] : []),
        ];
    }

    /** @return Collection<int, Pieza> */
    public function piezas(object $m, array $estados): Collection
    {
        return Pieza::with('guia')->whereIn('id', DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->whereIn('estado', $estados)->select('pieza_id'))->orderBy('codigo')->get();
    }

    /** Una ubicación de la zona de reparto del almacén de la sucursal (sugerida al armar). */
    private function ubicacionReparto(int $sucursalId): ?string
    {
        return DB::table('ubicacion_almacen as u')->join('zona_almacen as z', 'z.id', '=', 'u.zona_id')->join('almacen as a', 'a.id', '=', 'z.almacen_id')
            ->where('a.sucursal_id', $sucursalId)->where('z.tipo', 'REPARTO')->orderBy('u.codigo')->value('u.codigo');
    }

    /** Las piezas del mensajero de ese día que tenía que dejar en la oficina. */
    private function delMensajero(object $m): Collection
    {
        $j = $m->jornada_id ? Jornada::find($m->jornada_id) : null;

        return $j ? app(CierreJornada::class)->aDescargar($j)->load('guia') : collect();
    }

    private function exigirPorRecibir(object $m): void
    {
        $m->estado === 'LISTO' ?: throw ValidationException::withMessages(['minidespacho' => $m->recibido_en ? 'Este minidespacho ya se recibió.' : 'El mensajero todavía no cerró su descarga.']);
    }
}
