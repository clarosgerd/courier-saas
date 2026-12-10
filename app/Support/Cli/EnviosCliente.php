<?php

namespace App\Support\Cli;

use App\Models\Cliente;
use App\Models\EstadoTracking;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\IntentoEntrega;
use App\Models\Pago;
use App\Models\Reclamo;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use App\Support\Calendario\Calendario;
use App\Support\Reclamos\Reclamos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * StageCLI · CLI-03/11/12: los envíos del cliente (en un corporativo, los de todo el NIT) tal como
 * los ve él: estado con su nombre público, timeline sin datos internos, prueba de entrega e importes.
 */
class EnviosCliente
{
    /** Estados en que el envío terminó (no cuenta como activo). */
    public const FINALES = ['ENT', 'ANU'];

    /** "Con incidencia": intento fallido, en custodia, en devolución, o con una excepción abierta. */
    public const INCIDENCIA = ['NEN', 'CUS', 'DEV'];

    public const FILTROS = ['todos', 'activos', 'entregados', 'incidencia', 'por_cobrar'];

    /** @var array<string, string>|null */
    private ?array $nombres = null;

    public function base(Cliente $cliente): Builder
    {
        return Guia::query()->where('cliente_id', $cliente->id)->where('tipo', 'COURRIER');
    }

    public function filtrar(Builder $q, string $filtro): Builder
    {
        return match ($filtro) {
            'activos' => $q->whereNotIn('guia.estado', self::FINALES),
            'entregados' => $q->where('guia.estado', 'ENT'),
            'incidencia' => $q->where(fn ($w) => $w->whereIn('guia.estado', self::INCIDENCIA)
                ->orWhereHas('excepciones', fn ($e) => $e->where('estado', '<>', 'CERRADA'))),
            'por_cobrar' => $q->whereIn('guia.modalidad_pago', ['COLLECT', 'COD'])->whereNotIn('guia.estado', self::FINALES),
            default => $q,
        };
    }

    public function nombreEstado(string $codigo): string
    {
        $this->nombres ??= EstadoTracking::pluck('nombre_publico', 'codigo')->all();

        return $this->nombres[$codigo] ?? $codigo;
    }

    /** Fila de la lista / tarjeta móvil. */
    public function resumen(Guia $g): array
    {
        return [
            'id' => $g->id,
            'numero' => $g->numero,
            'creada_en' => self::local($g->getRawOriginal('created_at')),
            'estado' => ['codigo' => $g->estado, 'nombre' => $this->nombreEstado($g->estado)],
            'destinatario' => $g->destinatario['nombre'] ?? null,
            'destino' => $g->ciudadDestino?->nombre,
            'servicio' => $g->servicio?->nombre,
            'piezas' => (int) $g->total_piezas,
            'total' => (float) $g->importe_total,
            'modalidad_pago' => $g->modalidad_pago,
            /** Fecha estimada, o la de entrega si ya se entregó. */
            'fecha_estimada' => $g->fecha_estimada ? substr((string) $g->getRawOriginal('fecha_estimada'), 0, 10) : null,
            'entregada_en' => self::local($g->getRawOriginal('entregada_en')),
            'con_incidencia' => in_array($g->estado, self::INCIDENCIA, true) || (bool) ($g->excepciones_abiertas ?? false),
        ];
    }

    public function conResumen(Builder $q): Builder
    {
        return $q->with(['ciudadDestino:id,nombre', 'servicio:id,nombre'])
            ->withExists(['excepciones as excepciones_abiertas' => fn ($e) => $e->where('estado', '<>', 'CERRADA')]);
    }

    /** CLI-12: todo lo que ve el cliente de un envío. */
    public function detalle(Guia $g): array
    {
        $g->load(['ciudadOrigen:id,nombre', 'ciudadDestino:id,nombre', 'servicio:id,nombre', 'piezas' => fn ($q) => $q->orderBy('nro_pieza'),
            'cargos', 'sucursalRetiro:id,name,address']);
        $estadosPiezas = $g->piezas->pluck('estado')->unique();
        $entrega = $g->estado === 'ENT' ? IntentoEntrega::where('guia_id', $g->id)->where('resultado', 'ENTREGADO')->latest('id')->first() : null;
        $refEntrega = $g->estado === 'ENT'
            ? DB::table('evento_tracking')->where('guia_id', $g->id)->where('estado', 'ENT')->orderByDesc('ocurrido_en')->value('referencia')
            : null;
        $refEntrega = $refEntrega ? json_decode($refEntrega, true) : [];
        $enRuta = $g->estado === 'RUT' ? Tarea::with('user:id,name')->where('guia_id', $g->id)->where('tipo', 'ENTREGA')->latest('id')->first() : null;
        $recojo = $g->solicitudesRecojo()->latest('solicitud_recojo.id')->first();
        $pagos = Pago::where('guia_id', $g->id)->where('estado', 'CONFIRMADO')->orderBy('id')->get();

        return [
            ...$this->resumen($g->loadExists(['excepciones as excepciones_abiertas' => fn ($e) => $e->where('estado', '<>', 'CERRADA')])),
            'origen' => $g->ciudadOrigen?->nombre,
            'remitente' => $g->remitente,
            'destinatario_datos' => collect($g->destinatario)->only(['nombre', 'telefono', 'direccion'])->all(),
            'retira_en_sucursal' => $g->sucursalRetiro ? ['id' => $g->sucursalRetiro->id, 'nombre' => $g->sucursalRetiro->name, 'direccion' => $g->sucursalRetiro->address] : null,
            /** "Entregado parcial" cuando las piezas no están todas en el mismo estado. */
            'entregado_parcial' => $estadosPiezas->count() > 1 && $estadosPiezas->contains('ENT'),
            'piezas' => $g->piezas->map(fn ($p) => [
                'codigo' => $p->codigo, 'estado' => ['codigo' => $p->estado, 'nombre' => $this->nombreEstado($p->estado)],
                'tipo_embalaje' => $p->tipo_embalaje, 'peso_kg' => (float) $p->peso_kg, 'descripcion' => $p->descripcion,
            ])->values(),
            'timeline' => $this->timeline($g),
            /** En camino: la ventana horaria y el mensajero (la posición en vivo llegará con el GPS de StageMESSENGER). */
            'en_camino' => $enRuta ? [
                'mensajero' => $enRuta->user?->name,
                /** Posición del mensajero si reportó hace menos de 10 minutos (mapa en vivo). */
                'posicion' => $this->posicionMensajero($enRuta->user_id),
                'llega_desde' => $enRuta->ventana_desde ? substr((string) $enRuta->getRawOriginal('ventana_desde'), 11, 5) : null,
                'llega_hasta' => $enRuta->ventana_hasta ? substr((string) $enRuta->getRawOriginal('ventana_hasta'), 11, 5) : null,
            ] : null,
            'prueba_entrega' => $g->estado === 'ENT' ? [
                'recibio' => $entrega?->receptor_nombre,
                /** CI parcial: solo los 3 últimos dígitos. */
                'documento' => $entrega?->receptor_doc ? '•••'.substr($entrega->receptor_doc, -3) : null,
                'parentesco' => $entrega?->receptor_parentesco,
                'hora' => self::local($g->getRawOriginal('entregada_en')),
                'tiene_foto' => ! empty($refEntrega['pod_photo_url']),
                'tiene_firma' => ! empty($refEntrega['signature_url']),
            ] : null,
            'importes' => [
                'flete' => (float) $g->importe_flete, 'recargos' => (float) $g->importe_recargos, 'seguro' => (float) $g->importe_seguro,
                'total' => (float) $g->importe_total, 'monto_cod' => (float) $g->monto_cod,
                'detalle' => $g->cargos->map(fn ($c) => ['concepto' => $c->concepto, 'importe' => (float) $c->importe])->values(),
            ],
            'medio_pago' => $g->medio_pago_previsto,
            'pagos' => $pagos
                ->map(fn (Pago $p) => ['concepto' => $p->concepto, 'medio' => $p->medio, 'importe' => (float) $p->importe, 'pagado_en' => self::local($p->getRawOriginal('pagado_en'))])->values(),
            'facturas' => Factura::whereHas('guias', fn ($q) => $q->where('guia.id', $g->id))->orderBy('id')->get()
                ->map(fn (Factura $f) => ['id' => $f->id, 'numero' => $f->erp_numero, 'estado' => $f->estado, 'importe' => (float) $f->importe_total, 'pdf' => $f->erp_url_pdf])->values(),
            'recojo' => $recojo ? $this->recojoCorto($recojo) : null,
            /** CLI-17: si es una devolución, de qué guía; si no, su devolución (si tiene). */
            'es_retorno' => (bool) $g->es_retorno,
            'guia_original' => $g->es_retorno && $g->guia_original_id ? Guia::whereKey($g->guia_original_id)->first(['id', 'numero'])?->only(['id', 'numero']) : null,
            'devolucion' => $g->es_retorno ? null
                : Guia::where('guia_original_id', $g->id)->where('es_retorno', true)->where('estado', '<>', 'ANU')->latest('created_at')->first(['id', 'numero', 'estado'])?->only(['id', 'numero', 'estado']),
            /** CLI-16: los reclamos de este envío. */
            'reclamos' => Reclamo::where('guia_id', $g->id)->orderByDesc('numero')->get(['id', 'numero', 'estado'])
                ->map(fn (Reclamo $r) => ['id' => $r->id, 'numero' => $r->numero, 'estado' => Reclamos::ESTADOS[$r->estado] ?? $r->estado])->values(),
            'acciones' => [
                /** Antes del recojo y sin pagar (si ya se pagó, la anulación la hace la empresa). */
                'anular' => in_array($g->estado, ['PRE', 'RAS'], true) && $pagos->isEmpty(),
                'reimprimir' => ! in_array($g->estado, ['ANU'], true),
                'constancia' => $g->estado === 'ENT',
                /** CLI-16: reclamar (después de registrada y salvo anulada). */
                'reclamar' => ! in_array($g->estado, ['PRE', 'ANU'], true),
                /** CLI-17: crear la devolución de un envío entregado (una sola). */
                'devolver' => $g->estado === 'ENT' && ! $g->es_retorno
                    && ! Guia::where('guia_original_id', $g->id)->where('es_retorno', true)->where('estado', '<>', 'ANU')->exists(),
                /** CLI-17: mandarle al que devuelve el seguimiento por WhatsApp. */
                'enviar_enlace' => (bool) $g->es_retorno && ! in_array($g->estado, ['ANU', 'ENT'], true),
                'pagar_qr' => $g->medio_pago_previsto === 'QR' && ! in_array($g->estado, ['ANU'], true)
                    && ! Pago::where('guia_id', $g->id)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')->exists(),
            ],
        ];
    }

    /**
     * Eventos públicos (uno por estado y momento aunque haya varias piezas) y los cambios que pidió el
     * destinatario ("El destinatario cambió la fecha al 22/11").
     *
     * @return list<array{fecha: string, estado: string|null, titulo: string, detalle: string|null}>
     */
    /**
     * Un instante guardado por la aplicación (en UTC) como hora de Bolivia, 'Y-m-d H:i', que es lo que
     * ve el cliente. No va para horas de pared (ventanas de recojo, fecha estimada), que ya son locales.
     */
    public static function local(mixed $instante): ?string
    {
        return $instante === null || $instante === '' ? null
            : Carbon::parse((string) $instante, 'UTC')->setTimezone(Calendario::ZONA)->format('Y-m-d H:i');
    }

    public function timeline(Guia $g): array
    {
        $visibles = EstadoTracking::where('visible_publico', true)->pluck('codigo')->all();
        // Con la misma hora, en el orden lógico de los estados (si no, dos eventos del mismo segundo salen al azar).
        $eventos = DB::table('evento_tracking')->join('estado_tracking', 'estado_tracking.codigo', '=', 'evento_tracking.estado')
            ->where('evento_tracking.guia_id', $g->id)->whereIn('evento_tracking.estado', $visibles)
            ->orderBy('evento_tracking.ocurrido_en')->orderBy('estado_tracking.orden')
            ->get(['evento_tracking.estado', 'evento_tracking.ocurrido_en', 'evento_tracking.descripcion'])
            ->unique(fn ($e) => $e->estado.substr((string) $e->ocurrido_en, 0, 16))
            ->map(fn ($e) => [
                'fecha' => self::local($e->ocurrido_en), 'estado' => $e->estado,
                'titulo' => $this->nombreEstado($e->estado), 'detalle' => null,
            ]);
        $cambios = $g->solicitudesCambioEntrega()->where('estado', 'APLICADA')->get()
            ->map(fn ($c) => [
                'fecha' => self::local($c->getRawOriginal('solicitado_en')), 'estado' => null,
                'titulo' => match ($c->tipo) {
                    'FECHA' => 'El destinatario cambió la fecha'.($c->nueva_fecha ? ' al '.date('d/m', strtotime((string) $c->nueva_fecha)) : ''),
                    'DIRECCION' => 'El destinatario cambió el lugar de entrega',
                    'RETIRO_SUCURSAL' => 'El destinatario retirará en sucursal',
                    'AUTORIZADO' => 'El destinatario autorizó a otra persona a recibir',
                    default => 'El destinatario pidió un cambio',
                },
                'detalle' => null,
            ]);

        return $eventos->concat($cambios)->sortBy('fecha')->values()->all();
    }

    private function posicionMensajero(?int $userId): ?array
    {
        $u = $userId ? DB::selectOne('select ultima_posicion_en as en, ST_Y(ultima_posicion::geometry) as lat, ST_X(ultima_posicion::geometry) as lng from users where id = ?', [$userId]) : null;
        if (! $u?->en || substr((string) $u->en, 0, 19) < now()->subMinutes(10)->format('Y-m-d H:i:s')) {
            return null;
        }

        return ['lat' => (float) $u->lat, 'lng' => (float) $u->lng, 'actualizada_en' => substr((string) $u->en, 0, 19)];
    }

    public function recojoCorto(SolicitudRecojo $r): array
    {
        return [
            'id' => $r->id,
            'desde' => substr((string) $r->getRawOriginal('ventana_desde'), 0, 16),
            'hasta' => substr((string) $r->getRawOriginal('ventana_hasta'), 0, 16),
            'estado' => $r->estado,
        ];
    }

    /** Envíos del cliente en una colección (para el inicio). */
    public function lista(Collection $guias): array
    {
        return $guias->map(fn (Guia $g) => $this->resumen($g))->values()->all();
    }
}
