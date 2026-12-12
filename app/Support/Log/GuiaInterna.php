<?php

namespace App\Support\Log;

use App\Events\GuiaStatusChanged;
use App\Models\Despacho;
use App\Models\EventoTracking;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Manifiesto;
use App\Models\Pieza;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-12 Búsqueda y detalle interno de guía.
 *
 * Búsqueda única: número de guía, código de pieza, AWB (930-12345675), número de despacho o de
 * manifiesto, celular, carnet, NIT o nombre (remitente, destinatario o cliente).
 *
 * Detalle: cabecera (chips ASEGURADO, COD, COLLECT, CAMBIO DEL DESTINATARIO), resumen, piezas (con su
 * ubicación, contenedor y lecturas), tracking interno (con anulados), ruta (tramos y última milla),
 * seguro, cambios del destinatario, cobros, notificaciones y auditoría. Acciones: evento manual con
 * motivo, anular un evento, anular la guía.
 */
class GuiaInterna
{
    public function __construct(private AlmacenLog $almacen) {}

    /** @return array{tipo: string, guias: Collection<int, Guia>, referencia: array|null} */
    public function buscar(string $q): array
    {
        $q = trim($q);
        $digitos = preg_replace('/\D/', '', $q);
        $base = fn () => Guia::with(['sucursalOrigen:id,abreviatura', 'sucursalDestino:id,abreviatura', 'cliente:id,nombre']);

        if (preg_match('/^(\d{3})-(\d{4,})$/', $q, $m)) {
            $g = $base()->where('awb_prefijo', $m[1])->whereIn('numero', array_unique([(int) $m[2], (int) substr($m[2], 0, -1)]))->get();
            if ($g->isNotEmpty()) {
                return ['tipo' => 'AWB', 'guias' => $g, 'referencia' => null];
            }
        }
        if ($p = Pieza::whereRaw('upper(codigo) = upper(?)', [$q])->first()) {
            return ['tipo' => 'PIEZA', 'guias' => $base()->whereKey($p->guia_id)->get(), 'referencia' => ['pieza' => $p->codigo]];
        }
        if ($digitos !== '' && $digitos === $q) {
            $n = (int) $q;
            if (strlen($q) <= 12 && ($g = $base()->where('numero', $n)->get())->isNotEmpty()) {
                return ['tipo' => 'GUIA', 'guias' => $g, 'referencia' => null];
            }
            if (strlen($q) <= 12 && ($d = Despacho::where('numero', $n)->first())) {
                $ids = Pieza::whereIn('id', app(Despachos::class)->piezas($d)->pluck('id'))->pluck('guia_id')->unique();

                return ['tipo' => 'DESPACHO', 'guias' => $base()->whereIn('id', $ids)->get(), 'referencia' => ['despacho' => ['id' => $d->id, 'numero' => $d->numero, 'estado' => $d->estado]]];
            }
            if (strlen($q) <= 12 && ($m = Manifiesto::where('numero', $n)->first())) {
                $ids = DB::table('manifiesto_item')->where('manifiesto_id', $m->id)->whereNotNull('pieza_id')->join('pieza', 'pieza.id', '=', 'manifiesto_item.pieza_id')->pluck('pieza.guia_id')
                    ->merge(DB::table('manifiesto_item')->where('manifiesto_id', $m->id)->join('pieza', 'pieza.contenedor_id', '=', 'manifiesto_item.contenedor_id')->pluck('pieza.guia_id'))->unique();

                return ['tipo' => 'MANIFIESTO', 'guias' => $base()->whereIn('id', $ids)->get(), 'referencia' => ['manifiesto' => ['id' => $m->id, 'numero' => $m->numero, 'estado' => $m->estado]]];
            }
        }
        if (strlen($digitos) >= 6) {
            // Celular (remitente o destinatario), carnet o NIT (cliente o destinatario).
            $g = $base()->where(fn ($w) => $w->whereRaw("regexp_replace(coalesce(destinatario->>'telefono', ''), '\\D', '', 'g') like ?", ["%{$digitos}"])
                ->orWhereRaw("regexp_replace(coalesce(remitente->>'telefono', ''), '\\D', '', 'g') like ?", ["%{$digitos}"])
                ->orWhereRaw("coalesce(destinatario->>'documento', '') = ?", [$q])
                ->orWhereIn('cliente_id', DB::table('cliente')->where('nro_documento', $q)->orWhere('nit', $q)->orWhere('celular', 'like', "%{$digitos}")->select('id')))
                ->latest()->limit(50)->get();
            if ($g->isNotEmpty()) {
                return ['tipo' => 'CONTACTO', 'guias' => $g, 'referencia' => null];
            }
        }
        if (mb_strlen($q) >= 3) {
            $like = '%'.mb_strtolower($q).'%';
            $g = $base()->where(fn ($w) => $w->whereRaw("lower(destinatario->>'nombre') like ?", [$like])->orWhereRaw("lower(remitente->>'nombre') like ?", [$like])
                ->orWhereIn('cliente_id', DB::table('cliente')->whereRaw('lower(nombre) like ?', [$like])->select('id')))
                ->latest()->limit(50)->get();

            return ['tipo' => 'NOMBRE', 'guias' => $g, 'referencia' => null];
        }

        return ['tipo' => 'NADA', 'guias' => collect(), 'referencia' => null];
    }

    public function fila(Guia $g): array
    {
        return [
            'id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado,
            'origen' => $g->sucursalOrigen?->abreviatura, 'destino' => $g->sucursalDestino?->abreviatura,
            'cliente' => $g->cliente?->nombre, 'remitente' => $g->remitente['nombre'] ?? null, 'destinatario' => $g->destinatario['nombre'] ?? null,
            'creada_en' => Calendario::local($g->getRawOriginal('created_at')),
        ];
    }

    /** Detalle interno completo (todas las pestañas). */
    public function detalle(Guia $g, ?string $piezaId = null, bool $soloPublicos = false): array
    {
        $g->loadMissing(['sucursalOrigen:id,abreviatura,name', 'sucursalDestino:id,abreviatura,name', 'ciudadOrigen:id,nombre', 'ciudadDestino:id,nombre',
            'cliente:id,codigo,nombre,nro_documento,nit,celular', 'servicio:id,codigo,nombre']);
        $cambios = DB::table('solicitud_cambio_entrega')->where('guia_id', $g->id)->orderBy('solicitado_en')->get();

        return [
            'cabecera' => [
                'id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado,
                'estado_nombre' => DB::table('estado_tracking')->where('codigo', $g->estado)->value('nombre_interno'),
                'servicio' => $g->servicio?->nombre,
                /** LOG-17: retenida por un envío observado (no viaja hasta liberarla). */
                'retencion' => $g->retenida_en ? ['desde' => Calendario::local($g->getRawOriginal('retenida_en')), 'motivo' => $g->retenida_motivo,
                    'por' => DB::table('users')->where('id', $g->retenida_por)->value('name')] : null,
                'chips' => array_values(array_filter([
                    $g->asegurado ? 'ASEGURADO' : null, $g->modalidad_pago === 'COD' ? 'COD' : null, $g->modalidad_pago === 'COLLECT' ? 'COLLECT' : null,
                    $cambios->isNotEmpty() ? 'CAMBIO DEL DESTINATARIO' : null,
                    $g->retenida_en ? 'RETENIDA' : null,
                ])),
                'fecha_estimada' => $g->fecha_estimada?->toDateString(),
            ],
            'resumen' => [
                'remitente' => $g->remitente + ['cliente' => $g->cliente ? ['id' => $g->cliente->id, 'codigo' => $g->cliente->codigo, 'nombre' => $g->cliente->nombre,
                    'documento' => $g->cliente->nro_documento ?? $g->cliente->nit] : null,
                    'usuario' => $g->cliente_usuario_id ? DB::table('cliente_usuario')->where('id', $g->cliente_usuario_id)->value('nombre') : null,
                    'direccion_recojo' => $this->direccion($g->direccion_recojo_id)],
                'destinatario' => $g->destinatario + ['direccion_entrega' => $this->direccion($g->direccion_entrega_id)],
                'origen' => $g->sucursalOrigen?->abreviatura.' · '.$g->ciudadOrigen?->nombre,
                'destino' => $g->sucursalDestino?->abreviatura.' · '.$g->ciudadDestino?->nombre,
                'retiro_en_sucursal' => $g->sucursal_retiro_id ? $this->almacen->abreviatura($g->sucursal_retiro_id) : null,
                'codigo_ruteo' => $g->codigo_ruteo,
                'fechas' => [
                    'creada' => Calendario::local($g->getRawOriginal('created_at')), 'estimada' => $g->fecha_estimada?->toDateString(),
                    'entregada' => $g->entregada_en ? Calendario::local($g->getRawOriginal('entregada_en')) : null,
                ],
                'modalidad_pago' => $g->modalidad_pago, 'canal' => $g->canal,
                'totales' => ['flete' => (float) $g->importe_flete, 'recargos' => (float) $g->importe_recargos, 'seguro' => (float) $g->importe_seguro,
                    'total' => (float) $g->importe_total, 'cod' => (float) $g->monto_cod],
                'peso_tarifable_kg' => $g->peso_tarifable_kg !== null ? (float) $g->peso_tarifable_kg : null,
                /** AEREO o TERRESTRE: lo fijan sus piezas (una guía no mezcla). */
                'modo_transporte' => $g->modo_transporte,
                'anulada_motivo' => $g->anulada_motivo,
            ],
            'piezas' => $this->piezas($g),
            'tracking' => $this->tracking($g, $piezaId, $soloPublicos),
            'ruta' => $this->ruta($g),
            'seguro' => $g->asegurado ? $this->seguro($g) : null,
            'cambios' => $cambios->map(fn ($c) => $this->cambioJson($c))->values()->all(),
            'cobros' => $this->cobros($g),
            'notificaciones' => DB::table('notificacion')->where('guia_id', $g->id)->orderBy('created_at')->get(['canal', 'destino', 'contenido', 'estado', 'error', 'enviada_en', 'created_at'])
                ->map(fn ($n) => (array) $n)->all(),
            'respuestas' => DB::table('mensaje_entrante')->where('guia_id', $g->id)->orderBy('recibido_en')->get(['tipo', 'contenido', 'recibido_en'])->map(fn ($m) => (array) $m)->all(),
            'auditoria' => DB::table('activity_log')->leftJoin('users', fn ($j) => $j->on(DB::raw('users.id::text'), '=', DB::raw('activity_log.causer_id::text')))
                ->where('subject_type', Guia::class)->where('subject_id', $g->id)->orderBy('activity_log.created_at')
                ->get(['activity_log.created_at', 'activity_log.description', 'activity_log.properties', 'users.name as usuario'])
                ->map(fn ($a) => ['fecha' => Calendario::local($a->created_at), 'usuario' => $a->usuario, 'accion' => $a->description,
                    'cambios' => json_decode($a->properties ?? '{}', true)])->all(),
        ];
    }

    public static function cambioJson(object $c): array
    {
        $antes = json_decode($c->valores_anteriores ?? 'null', true);
        $despues = array_filter([
            'fecha' => $c->nueva_fecha, 'franja' => $c->nueva_franja,
            'direccion' => $c->nueva_direccion_id ? DB::table('direccion')->where('id', $c->nueva_direccion_id)->selectRaw("concat_ws(' ', calle, numero) as t")->value('t') : null,
            'sucursal_retiro' => $c->sucursal_retiro_id ? DB::table('branches')->where('id', $c->sucursal_retiro_id)->value('abreviatura') : null,
            'autorizado' => $c->autorizado_nombre ? trim("{$c->autorizado_nombre} (CI {$c->autorizado_doc}) {$c->autorizado_relacion}") : null,
            'instrucciones' => $c->instrucciones,
        ], fn ($v) => $v !== null && $v !== '');

        return [
            'id' => $c->id, 'guia_id' => $c->guia_id, 'tipo' => $c->tipo, 'canal' => $c->canal, 'estado' => $c->estado, 'recargo' => (float) $c->recargo,
            'antes' => $antes, 'despues' => $despues,
            /** Para "ver en mapa la nueva dirección". */
            'nueva_direccion' => $c->nueva_direccion_id ? (array) DB::selectOne('select id, ST_Y(punto::geometry) as lat, ST_X(punto::geometry) as lng from direccion where id = ?', [$c->nueva_direccion_id]) : null,
            'solicitado_en' => Calendario::local($c->solicitado_en),
            'resuelto_en' => $c->resuelto_en ? Calendario::local($c->resuelto_en) : null,
            'motivo_rechazo' => $c->motivo_rechazo,
        ];
    }

    /** Evento manual (con motivo) para todas las piezas o una. */
    public function eventoManual(Guia $g, User $user, string $estado, string $motivo, ?string $piezaId, ?int $sucursalId): void
    {
        if (in_array($g->estado, ['ANU'], true)) {
            throw ValidationException::withMessages(['estado' => 'La guía está anulada.']);
        }
        $piezas = Pieza::with('guia')->where('guia_id', $g->id)->when($piezaId, fn ($q) => $q->whereKey($piezaId))->get();
        if ($piezas->isEmpty()) {
            throw ValidationException::withMessages(['pieza_id' => 'La pieza no es de esta guía.']);
        }
        DB::transaction(function () use ($piezas, $estado, $motivo, $user, $sucursalId) {
            foreach ($piezas as $p) {
                $p->guia->eventos()->create(['pieza_id' => $p->id, 'estado' => $estado, 'ocurrido_en' => now(), 'user_id' => $user->id,
                    'sucursal_id' => $sucursalId, 'descripcion' => mb_substr("Manual: {$motivo}", 0, 200), 'nota_interna' => $motivo]);
            }
            $this->sincronizarGuia($piezas->first()->guia->fresh());
        });
    }

    /**
     * Anular un evento: otro evento que lo anula (la tabla es inmutable). La pieza vuelve al estado de
     * su último evento vigente y la guía se alinea.
     */
    public function anularEvento(Guia $g, EventoTracking $e, User $user, string $motivo): void
    {
        if ($e->guia_id !== $g->id || $e->anula_evento_id || EventoTracking::where('anula_evento_id', $e->id)->exists()) {
            throw ValidationException::withMessages(['evento' => 'Ese evento no se puede anular (ya está anulado o es una anulación).']);
        }
        DB::transaction(function () use ($g, $e, $user, $motivo) {
            $g->eventos()->create(['pieza_id' => $e->pieza_id, 'estado' => $e->estado, 'ocurrido_en' => now(), 'user_id' => $user->id,
                'anula_evento_id' => $e->id, 'descripcion' => mb_substr("Anula el evento {$e->estado}: {$motivo}", 0, 200), 'nota_interna' => $motivo]);
            $anulados = EventoTracking::whereNotNull('anula_evento_id')->where('guia_id', $g->id)->pluck('anula_evento_id');
            $vigente = EventoTracking::where('pieza_id', $e->pieza_id)->whereNull('anula_evento_id')->whereNotIn('id', $anulados)
                ->orderByDesc('ocurrido_en')->orderByDesc('registrado_en')->value('estado');
            Pieza::whereKey($e->pieza_id)->update(['estado' => $vigente ?? 'PRE']);
            $this->sincronizarGuia($g->fresh());
        });
    }

    /** Anular la guía (con motivo): evento ANU por pieza y se cancelan sus tareas pendientes. */
    public function anularGuia(Guia $g, User $user, string $motivo): void
    {
        if (in_array($g->estado, ['ENT', 'ANU'], true)) {
            throw ValidationException::withMessages(['guia' => 'La guía ya está '.($g->estado === 'ENT' ? 'entregada' : 'anulada').'.']);
        }
        DB::transaction(function () use ($g, $user, $motivo) {
            foreach ($g->piezas()->pluck('id') as $piezaId) {
                $g->eventos()->create(['pieza_id' => $piezaId, 'estado' => 'ANU', 'ocurrido_en' => now(), 'user_id' => $user->id,
                    'descripcion' => mb_substr("Anulada: {$motivo}", 0, 200), 'nota_interna' => $motivo]);
            }
            Tarea::where('guia_id', $g->id)->whereIn('estado', ['PENDIENTE', 'ASIGNADA', 'EN_CAMINO'])
                ->update(['estado' => 'CANCELADA', 'observaciones' => 'Guía anulada', 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
            $anterior = $g->estado;
            $g->update(['estado' => 'ANU', 'anulada_motivo' => $motivo]);
            GuiaStatusChanged::dispatch($g->fresh(), $anterior);
        });
    }

    /** Rutas de archivos de una evidencia (POD, recojo) con su tipo y URL. */
    public static function archivos(Guia $g, ?array $ref): array
    {
        $tipos = ['fotos' => 'FOTO', 'firma' => 'FIRMA', 'foto_documento' => 'DOCUMENTO', 'foto_fachada' => 'FACHADA', 'fotos_seguro' => 'FOTO_SEGURO'];
        $r = [];
        foreach ($tipos as $clave => $tipo) {
            foreach ((array) ($ref[$clave] ?? []) as $path) {
                if (is_string($path) && self::esEvidenciaDe($g, $path)) {
                    $r[] = ['tipo' => $tipo, 'path' => $path, 'url' => "/log/guias/{$g->id}/evidencia?path=".rawurlencode($path)];
                }
            }
        }

        return $r;
    }

    /** Solo archivos guardados para esta guía (POD y recojo). */
    public static function esEvidenciaDe(Guia $g, string $path): bool
    {
        return ! str_contains($path, '..') && (str_starts_with($path, "pod/{$g->id}/") || str_starts_with($path, "recojos/{$g->id}/"));
    }

    /** La guía toma el estado de sus piezas cuando todas coinciden. */
    private function sincronizarGuia(Guia $g): void
    {
        $estados = Pieza::where('guia_id', $g->id)->distinct()->pluck('estado');
        if ($estados->count() === 1 && $estados->first() !== $g->estado) {
            $anterior = $g->estado;
            $g->update(['estado' => $estados->first()]);
            GuiaStatusChanged::dispatch($g->fresh(), $anterior);
        }
    }

    private function piezas(Guia $g): array
    {
        $lecturas = DB::table('lectura')->leftJoin('users', 'users.id', '=', 'lectura.user_id')->leftJoin('ubicacion_almacen as u', 'u.id', '=', 'lectura.ubicacion_id')
            ->whereIn('lectura.pieza_id', Pieza::where('guia_id', $g->id)->select('id'))->orderByDesc('lectura.leido_en')
            ->get(['lectura.pieza_id', 'lectura.tipo', 'lectura.resultado', 'lectura.leido_en', 'lectura.detalle', 'users.name as usuario', 'u.codigo as ubicacion'])->groupBy('pieza_id');

        return Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->get()->map(function (Pieza $p) use ($lecturas) {
            $vol = $p->largo_cm && $p->ancho_cm && $p->alto_cm ? round((float) $p->largo_cm * (float) $p->ancho_cm * (float) $p->alto_cm / 5000, 2) : null;
            $ultimo = EventoTracking::where('pieza_id', $p->id)->whereNull('anula_evento_id')->latest('ocurrido_en')->first(['estado', 'ocurrido_en']);

            return [
                'id' => $p->id, 'codigo' => $p->codigo, 'embalaje' => $p->tipo_embalaje, 'tipo_envio' => $p->tipo_envio, 'categoria' => $p->categoria,
                'peso_kg' => $p->peso_kg !== null ? (float) $p->peso_kg : null,
                'medidas_cm' => $p->largo_cm ? [(float) $p->largo_cm, (float) $p->ancho_cm, (float) $p->alto_cm] : null, 'peso_volumetrico_kg' => $vol,
                'estado' => $p->estado,
                'ubicacion' => $p->ubicacion_id ? DB::table('ubicacion_almacen')->where('id', $p->ubicacion_id)->value('codigo') : null,
                'contenedor' => $p->contenedor_id ? DB::table('contenedor')->where('id', $p->contenedor_id)->value('codigo') : null,
                'ultimo_evento' => $ultimo ? ['estado' => $ultimo->estado, 'en' => Calendario::local($ultimo->getRawOriginal('ocurrido_en'))] : null,
                'lecturas' => ($lecturas[$p->id] ?? collect())->map(fn ($l) => ['tipo' => $l->tipo, 'resultado' => $l->resultado, 'leido_en' => Calendario::local($l->leido_en),
                    'usuario' => $l->usuario, 'ubicacion' => $l->ubicacion, 'detalle' => $l->detalle])->values()->all(),
            ];
        })->all();
    }

    private function tracking(Guia $g, ?string $piezaId, bool $soloPublicos): array
    {
        $anuladoPor = EventoTracking::with('user:id,name')->where('guia_id', $g->id)->whereNotNull('anula_evento_id')->get()->keyBy('anula_evento_id');

        return DB::table('evento_tracking as e')->join('estado_tracking as et', 'et.codigo', '=', 'e.estado')->join('pieza', 'pieza.id', '=', 'e.pieza_id')
            ->leftJoin('users', 'users.id', '=', 'e.user_id')->leftJoin('branches', 'branches.id', '=', 'e.sucursal_id')
            ->where('e.guia_id', $g->id)->whereNull('e.anula_evento_id')
            ->when($piezaId, fn ($q) => $q->where('e.pieza_id', $piezaId))->when($soloPublicos, fn ($q) => $q->where('et.visible_publico', true))
            ->orderBy('e.ocurrido_en')->orderBy('e.registrado_en')
            ->selectRaw('e.id, e.estado, et.nombre_interno, et.visible_publico, e.ocurrido_en, pieza.codigo as pieza, users.name as usuario, branches.abreviatura as sucursal,
                e.descripcion, e.nota_interna, e.referencia, ST_Y(e.punto::geometry) as lat, ST_X(e.punto::geometry) as lng')
            ->get()->map(fn ($e) => [
                'id' => $e->id, 'estado' => $e->estado, 'nombre' => $e->nombre_interno, 'publico' => (bool) $e->visible_publico,
                'ocurrido_en' => Calendario::local($e->ocurrido_en), 'pieza' => $e->pieza, 'usuario' => $e->usuario, 'sucursal' => $e->sucursal,
                'descripcion' => $e->descripcion, 'nota_interna' => $e->nota_interna,
                'coordenadas' => $e->lat !== null ? ['lat' => (float) $e->lat, 'lng' => (float) $e->lng] : null,
                'evidencias' => json_decode($e->referencia ?? 'null', true),
                /** Fotos, firma y documentos del evento, con la URL para verlos (`GET /log/guias/{guia}/evidencia?path=`). */
                'archivos' => self::archivos($g, json_decode($e->referencia ?? 'null', true)),
                /** Anulado (se ve en gris tachado) y quién lo anuló. */
                'anulado' => isset($anuladoPor[$e->id]) ? ['por' => $anuladoPor[$e->id]->user?->name, 'motivo' => $anuladoPor[$e->id]->nota_interna] : null,
            ])->all();
    }

    private function ruta(Guia $g): array
    {
        $tramos = DB::table('guia_tramo as t')->leftJoin('branches as d', 'd.id', '=', 't.sucursal_desde_id')->leftJoin('branches as h', 'h.id', '=', 't.sucursal_hasta_id')
            ->leftJoin('despacho', 'despacho.id', '=', 't.despacho_id')->where('t.guia_id', $g->id)->orderBy('t.orden')
            ->get(['t.orden', 'd.abreviatura as desde', 'h.abreviatura as hasta', 't.estado', 't.eta_salida', 't.eta_llegada', 't.salida_real', 't.llegada_real', 'despacho.numero as despacho']);
        $tarea = Tarea::with(['user:id,name', 'ruta:id,fecha'])->where('guia_id', $g->id)->where('tipo', 'ENTREGA')->where('estado', '<>', 'CANCELADA')->latest('id')->first();
        // Horas de pared (eta de tramos y de la tarea): se guardan con los dígitos de La Paz.
        $h = fn ($v) => $v ? substr((string) $v, 0, 16) : null;

        return [
            'tramos' => $tramos->map(fn ($t) => ['orden' => $t->orden, 'desde' => $t->desde, 'hasta' => $t->hasta, 'estado' => $t->estado, 'despacho' => $t->despacho,
                'eta_salida' => $h($t->eta_salida), 'eta_llegada' => $h($t->eta_llegada), 'salida_real' => Calendario::localONull($t->salida_real), 'llegada_real' => Calendario::localONull($t->llegada_real)])->all(),
            'ultima_milla' => $tarea ? [
                'mensajero' => $tarea->user?->name, 'ruta_id' => $tarea->ruta_id, 'fecha' => $tarea->ruta?->fecha?->toDateString(), 'orden' => $tarea->orden,
                'eta' => $h($tarea->getRawOriginal('eta')), 'estado' => $tarea->estado,
                'ventana' => $tarea->getRawOriginal('ventana_desde') ? substr((string) $tarea->getRawOriginal('ventana_desde'), 11, 5).'–'.substr((string) $tarea->getRawOriginal('ventana_hasta'), 11, 5) : null,
            ] : null,
        ];
    }

    private function seguro(Guia $g): ?array
    {
        $s = DB::table('guia_seguro')->where('guia_id', $g->id)->first();

        return $s ? [
            'categoria' => $s->categoria, 'aseguradora' => $s->aseguradora, 'certificado' => $s->nro_certificado,
            'valor_asegurado' => (float) $s->valor_asegurado, 'prima' => (float) $s->prima, 'tasa' => (float) $s->tasa, 'contenido' => $s->contenido,
            'articulos' => DB::table('guia_seguro_item')->where('guia_id', $g->id)->get(['articulo', 'marca', 'modelo', 'serie_imei', 'estado', 'cantidad', 'valor_unitario', 'valor_total'])
                ->map(fn ($a) => (array) $a)->all(),
        ] : null;
    }

    private function cobros(Guia $g): array
    {
        return [
            'cargos' => DB::table('guia_cargo')->where('guia_id', $g->id)->get(['concepto', 'descripcion', 'importe'])->map(fn ($c) => ['concepto' => $c->concepto, 'descripcion' => $c->descripcion, 'importe' => (float) $c->importe])->all(),
            'pagos' => DB::table('pago')->leftJoin('users', 'users.id', '=', 'pago.cobrado_por')->where('pago.guia_id', $g->id)->orderBy('pago.created_at')
                ->get(['pago.id', 'pago.concepto', 'pago.medio', 'pago.importe', 'pago.estado', 'pago.referencia_externa', 'pago.jornada_id', 'pago.pagado_en', 'users.name as cobrado_por'])
                ->map(fn ($p) => [...(array) $p, 'importe' => (float) $p->importe, 'pagado_en' => $p->pagado_en ? Calendario::local($p->pagado_en) : null,
                    'arqueo' => $p->jornada_id ? DB::table('arqueo')->where('jornada_id', $p->jornada_id)->first(['id', 'estado', 'importe_esperado', 'importe_entregado']) : null])->all(),
            'facturas' => DB::table('factura_guia')->join('factura', 'factura.id', '=', 'factura_guia.factura_id')->where('factura_guia.guia_id', $g->id)
                ->get(['factura.id', 'factura.estado', 'factura.erp_numero', 'factura.erp_cuf', 'factura.erp_url_pdf', 'factura_guia.importe'])
                ->map(fn ($f) => [...(array) $f, 'erp_url_pdf' => (new Factura)->forceFill((array) $f)->urlDocumento()])->all(),
        ];
    }

    private function direccion(?int $id): ?array
    {
        if (! $id) {
            return null;
        }
        $d = DB::selectOne("select id, alias, concat_ws(' ', calle, numero) as texto, referencia, horario_recepcion, ST_Y(punto::geometry) as lat, ST_X(punto::geometry) as lng from direccion where id = ?", [$id]);

        return $d ? ['id' => $d->id, 'alias' => $d->alias, 'texto' => $d->texto, 'referencia' => $d->referencia,
            'horario_recepcion' => json_decode($d->horario_recepcion ?? 'null', true), 'lat' => $d->lat !== null ? (float) $d->lat : null, 'lng' => $d->lng !== null ? (float) $d->lng : null] : null;
    }
}
