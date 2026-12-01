<?php

namespace App\Support\Box;

use App\Actions\Mostrador\AdmitirEnvioAction;
use App\Events\GuiaStatusChanged;
use App\Models\BoxPaquete;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ParametrosEmpresa;
use App\Support\Plataforma\CruceEmpresas;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Envío encadenado entre empresas (modelo v14): StageBOX · BOX-05 "Envíos al interior" y
 * StageLOG · LOG-23 "Envíos de otras empresas".
 *
 * La empresa de origen (el casillero) pide convenio de ENTREGA a una courier de la plataforma; la
 * courier lo aprueba con su cliente corporativo a crédito, el servicio y las ciudades que atiende.
 * Con el convenio aprobado, el casillero manda la solicitud (paquetes de un mismo cliente,
 * destinatario, dirección en la ciudad, quién paga el tramo). La courier la ve en su bandeja y la
 * acepta (crea su propia guía: a crédito de la empresa de origen o por cobrar al destinatario) o la
 * rechaza con motivo. Al aceptarla, los paquetes del casillero pasan a TRF "En camino a su ciudad"; y
 * cada cambio de estado de la guía de la courier (en ruta, entregado, intento fallido) se refleja en
 * el casillero. Cada empresa solo ve lo que la otra comparte para ese envío.
 *
 * Todo cruce a la otra base pasa por `CruceEmpresas::en`, fuera de transacciones.
 */
class InteriorBox
{
    public function __construct(private AdmitirEnvioAction $admision) {}

    // ── Lado de la empresa de origen (StageBOX) ──────────────────────────────────────────────────

    /** Pedir convenio de entrega a una courier de la plataforma. */
    public function solicitarConvenio(string $empresa): array
    {
        $destino = CruceEmpresas::empresa($empresa) ?? throw ValidationException::withMessages(['empresa' => 'No hay ninguna empresa con ese identificador en la plataforma.']);
        if ($destino->id === tenant('id')) {
            throw ValidationException::withMessages(['empresa' => 'No podés hacer un convenio con tu propia empresa.']);
        }
        $yo = ['tenant_origen_id' => (string) tenant('id'), 'origen_nombre' => mb_substr((string) (ParametrosEmpresa::valor('datos', 'razon_social') ?: tenant('name')), 0, 150),
            'origen_nit' => ParametrosEmpresa::valor('datos', 'nit'), 'origen_telefono' => ParametrosEmpresa::valor('datos', 'telefono'), 'tipo' => 'ENTREGA'];
        CruceEmpresas::en($destino, function () use ($yo) {
            $c = DB::table('convenio_interlinea')->where('tenant_origen_id', $yo['tenant_origen_id'])->where('tipo', 'ENTREGA')->first();
            if (! $c) {
                DB::table('convenio_interlinea')->insert($yo + ['estado' => 'SOLICITADO', 'solicitado_en' => now()->format('Y-m-d H:i:s')]);
            } elseif ($c->estado === 'RECHAZADO') {
                DB::table('convenio_interlinea')->where('id', $c->id)->update(['estado' => 'SOLICITADO', 'solicitado_en' => now()->format('Y-m-d H:i:s'), 'resuelto_en' => null]);
            }
        });
        DB::table('convenio_saliente')->updateOrInsert(['tenant_destino_id' => $destino->id, 'tipo' => 'ENTREGA'], ['destino_nombre' => mb_substr((string) $destino->name, 0, 150)]);

        return $this->convenio($destino);
    }

    /** Mis convenios de entrega, con lo que la courier comparte: estado, ciudades, servicio y crédito. */
    public function convenios(): array
    {
        return DB::table('convenio_saliente')->where('tipo', 'ENTREGA')->orderBy('destino_nombre')->get()
            ->map(fn ($c) => ($t = Tenant::find($c->tenant_destino_id)) ? $this->convenio($t) : null)->filter()->values()->all();
    }

    /** Solicitud de envío al interior. */
    public function solicitarEnvio(array $d, User $u): array
    {
        $paquetes = BoxPaquete::with('casillero.cliente')->whereIn('id', $d['paquete_ids'])->get();
        if ($paquetes->count() !== count(array_unique($d['paquete_ids']))) {
            throw ValidationException::withMessages(['paquete_ids' => 'Algún paquete no existe.']);
        }
        if ($paquetes->pluck('casillero_id')->unique()->count() > 1) {
            throw ValidationException::withMessages(['paquete_ids' => 'Los paquetes tienen que ser del mismo cliente.']);
        }
        foreach ($paquetes as $p) {
            if (! in_array($p->estado, ['LISTO', 'EN_CAMINO'], true)) {
                throw ValidationException::withMessages(['paquete_ids' => "{$p->codigo} no está en Bolivia para mandarlo al interior ({$p->estado})."]);
            }
            if ($this->enEnvioActivo($p->id)) {
                throw ValidationException::withMessages(['paquete_ids' => "{$p->codigo} ya está en un envío al interior."]);
            }
        }
        $destino = Tenant::find($d['empresa_id']) ?? throw ValidationException::withMessages(['empresa_id' => 'Empresa desconocida.']);
        $conv = $this->convenio($destino);
        if ($conv['estado'] !== 'APROBADO') {
            throw ValidationException::withMessages(['empresa_id' => "{$conv['empresa']} no tiene aprobado el convenio de entrega con tu empresa."]);
        }
        $ciudad = strtoupper($d['ciudad_destino']);
        if (! in_array($ciudad, $conv['ciudades'], true)) {
            throw ValidationException::withMessages(['ciudad_destino' => "{$conv['empresa']} no atiende esa ciudad por el convenio."]);
        }
        foreach ($paquetes as $p) {
            // La courier del interior no cobra lo del casillero: tiene que estar pagado (QR) antes.
            if (! PagoBox::pagado($p)) {
                $bs = PagoBox::importeBsHoy($p);
                throw ValidationException::withMessages(['paquete_ids' => "{$p->codigo} tiene ".($bs !== null ? 'Bs '.number_format($bs, 2, ',', '.') : 'USD '.number_format((float) $p->importe_usd, 2, ',', '.'))
                    .' por pagar: pagalo con QR antes de mandarlo al interior.']);
            }
        }
        $cliente = $paquetes->first()->casillero?->cliente;
        $destinatario = array_filter(['nombre' => $d['destinatario']['nombre'] ?? $cliente?->nombre, 'celular' => $d['destinatario']['celular'] ?? $cliente?->celular,
            'documento' => $d['destinatario']['documento'] ?? $cliente?->nro_documento, 'direccion' => $d['direccion'], 'referencia' => $d['referencia'] ?? null,
            'lat' => $d['lat'] ?? null, 'lng' => $d['lng'] ?? null], fn ($v) => $v !== null);
        $fila = ['tenant_contraparte_id' => $destino->id, 'contraparte_nombre' => mb_substr((string) $destino->name, 0, 150), 'destinatario' => json_encode($destinatario),
            'ciudad_destino' => $ciudad, 'piezas' => $paquetes->count(), 'peso_kg' => round((float) $paquetes->sum('peso_kg'), 2), 'quien_paga' => $d['quien_paga'] ?? 'INCLUIDO',
            'token_publico' => Str::lower(Str::random(32)), 'solicitado_en' => now()->format('Y-m-d H:i:s')];
        $id = DB::table('envio_encadenado')->insertGetId($fila + ['rol' => 'ORIGEN',
            'paquetes' => json_encode($paquetes->map(fn ($p) => ['paquete_id' => $p->id, 'guia_id' => $p->guia_id, 'codigo' => $p->codigo, 'peso_kg' => (float) $p->peso_kg])->values())]);
        $origen = ['tenant_contraparte_id' => (string) tenant('id'), 'contraparte_nombre' => mb_substr((string) (ParametrosEmpresa::valor('datos', 'razon_social') ?: tenant('name')), 0, 150)];
        $bultos = $paquetes->map(fn ($p) => ['codigo' => $p->codigo, 'peso_kg' => (float) $p->peso_kg, 'contenido' => $p->contenido])->values();
        $remoto = CruceEmpresas::en($destino, fn () => DB::table('envio_encadenado')->insertGetId(array_merge($fila, $origen, ['rol' => 'DESTINO',
            'contraparte_envio_id' => $id, 'paquetes' => json_encode($bultos)])));
        DB::table('envio_encadenado')->where('id', $id)->update(['contraparte_envio_id' => $remoto]);

        return $this->envioJson(DB::table('envio_encadenado')->find($id));
    }

    public function envios(?string $estado): array
    {
        return DB::table('envio_encadenado')->where('rol', 'ORIGEN')->when($estado, fn ($q, $e) => $q->where('estado', $e))->orderByDesc('id')->limit(200)->get()
            ->map(fn ($e) => $this->envioJson($e))->values()->all();
    }

    /** Detalle con el rastreo unificado: los eventos públicos de las dos empresas. */
    /**
     * Rastreo unificado de un paquete (CLI-21): el tramo del casillero y, si fue al interior, el de la
     * courier, cada uno con su empresa y sus eventos públicos en orden.
     */
    public function rastreoPaquete(BoxPaquete $p): array
    {
        $tramos = [['empresa' => (string) (tenant('name') ?? tenant('id')),
            'eventos' => collect($p->guia_id ? $this->eventosPublicos([$p->guia_id], '') : [])->sortBy('ocurrido_en')->map(fn ($x) => collect($x)->except('empresa')->all())->values()->all()]];
        $e = DB::table('envio_encadenado')->where('rol', 'ORIGEN')->where('estado', 'ACEPTADO')
            ->whereRaw('paquetes @> ?::jsonb', [json_encode([['paquete_id' => $p->id]])])->latest('id')->first();
        if ($e && $e->guia_contraparte_id && ($t = Tenant::find($e->tenant_contraparte_id))) {
            $eventos = CruceEmpresas::en($t, fn () => $this->eventosPublicos([$e->guia_contraparte_id], ''));
            $tramos[] = ['empresa' => $e->contraparte_nombre, 'guia' => $e->guia_contraparte_numero,
                'eventos' => collect($eventos)->sortBy('ocurrido_en')->map(fn ($x) => collect($x)->except('empresa')->all())->values()->all()];
        }

        return $tramos;
    }

    public function detalle(int $id): array
    {
        $e = DB::table('envio_encadenado')->where('rol', 'ORIGEN')->find($id) ?? abort(404);
        $guias = collect(json_decode($e->paquetes, true))->pluck('guia_id');
        $propios = $this->eventosPublicos($guias->all(), (string) (tenant('name') ?? tenant('id')));
        $ajenos = $e->guia_contraparte_id && ($t = Tenant::find($e->tenant_contraparte_id))
            ? CruceEmpresas::en($t, fn () => $this->eventosPublicos([$e->guia_contraparte_id], $e->contraparte_nombre)) : [];

        return $this->envioJson($e) + ['rastreo' => collect([...$propios, ...$ajenos])->sortBy('ocurrido_en')->values()];
    }

    // ── Lado de la courier que entrega (StageLOG) ────────────────────────────────────────────────

    /** Bandeja de solicitudes de otras empresas. */
    public function bandeja(?string $estado): array
    {
        return DB::table('envio_encadenado')->where('rol', 'DESTINO')->when($estado, fn ($q, $e) => $q->where('estado', $e), fn ($q) => $q->where('estado', 'SOLICITADO'))
            ->orderBy('solicitado_en')->limit(200)->get()->map(fn ($e) => $this->envioJson($e))->values()->all();
    }

    /** Aceptar: la courier crea su guía y el casillero ve "En camino a su ciudad". */
    public function aceptar(int $id, Branch $sucursal, User $u): array
    {
        $e = DB::table('envio_encadenado')->where('rol', 'DESTINO')->find($id) ?? abort(404);
        if ($e->estado !== 'SOLICITADO') {
            throw ValidationException::withMessages(['envio' => 'La solicitud ya fue '.mb_strtolower($e->estado).'.']);
        }
        $c = DB::table('convenio_interlinea')->where('tenant_origen_id', $e->tenant_contraparte_id)->where('tipo', 'ENTREGA')->first();
        if (! $c || $c->estado !== 'APROBADO') {
            throw ValidationException::withMessages(['envio' => 'El convenio con esa empresa no está aprobado.']);
        }
        $dest = json_decode($e->destinatario, true);
        $r = $this->admision->admitir([
            'cliente_id' => $c->cliente_id, 'servicio_id' => $c->servicio_id, 'modalidad_pago' => $e->quien_paga === 'CLIENTE' ? 'COLLECT' : 'CREDITO',
            'ciudad_destino_id' => Ciudad::where('codigo', $e->ciudad_destino)->value('id'),
            'destinatario' => ['nombre' => $dest['nombre'], 'celular' => (string) ($dest['celular'] ?? ''), 'documento' => $dest['documento'] ?? null,
                'direccion' => trim($dest['direccion'].(isset($dest['referencia']) ? " ({$dest['referencia']})" : '')), 'lat' => $dest['lat'] ?? null, 'lng' => $dest['lng'] ?? null],
            'piezas' => collect(json_decode($e->paquetes, true))->map(fn ($b) => ['codigo_interlinea' => $b['codigo'], 'peso_kg' => max(0.01, (float) $b['peso_kg']),
                'descripcion' => $b['contenido'] ?? null])->all(),
            'guia_extra' => ['descripcion' => mb_substr("Envío de {$e->contraparte_nombre}", 0, 200)],
        ], $sucursal, $u);
        $g = $r['guia'];
        DB::table('envio_encadenado')->where('id', $e->id)->update(['estado' => 'ACEPTADO', 'guia_id' => $g->id, 'resuelto_en' => now()->format('Y-m-d H:i:s'), 'resuelto_por' => $u->id]);
        $yo = (string) (tenant('name') ?? tenant('id'));
        $numero = (string) $g->numero;
        $this->enOrigen($e, fn () => $this->aceptadoEnOrigen((int) $e->contraparte_envio_id, $g->id, $numero, $yo));

        return $this->envioJson(DB::table('envio_encadenado')->find($e->id)) + ['guia' => ['id' => $g->id, 'numero' => $g->numero]];
    }

    public function rechazar(int $id, string $motivo, User $u): array
    {
        $e = DB::table('envio_encadenado')->where('rol', 'DESTINO')->find($id) ?? abort(404);
        if ($e->estado !== 'SOLICITADO') {
            throw ValidationException::withMessages(['envio' => 'La solicitud ya fue '.mb_strtolower($e->estado).'.']);
        }
        DB::table('envio_encadenado')->where('id', $e->id)->update(['estado' => 'RECHAZADO', 'motivo_rechazo' => $motivo, 'resuelto_en' => now()->format('Y-m-d H:i:s'), 'resuelto_por' => $u->id]);
        $this->enOrigen($e, fn () => DB::table('envio_encadenado')->where('id', $e->contraparte_envio_id)->update(['estado' => 'RECHAZADO', 'motivo_rechazo' => $motivo,
            'resuelto_en' => now()->format('Y-m-d H:i:s')]));

        return $this->envioJson(DB::table('envio_encadenado')->find($e->id));
    }

    /**
     * Un cambio de estado de una guía de la courier que viene de un envío encadenado: se refleja en
     * la empresa de origen (lo dispara el listener, después del commit).
     */
    public function reflejar(string $guiaId, string $estado): void
    {
        $e = DB::table('envio_encadenado')->where('rol', 'DESTINO')->where('guia_id', $guiaId)->where('estado', 'ACEPTADO')->first();
        if (! $e) {
            return;
        }
        $yo = (string) (tenant('name') ?? tenant('id'));
        $publico = (string) DB::table('estado_tracking')->where('codigo', $estado)->value('nombre_publico');
        $this->enOrigen($e, fn () => $this->eventoEnOrigen((int) $e->contraparte_envio_id, $estado, "{$yo}: {$publico}"));
    }

    // ── Internos ─────────────────────────────────────────────────────────────────────────────────

    private function convenio(Tenant $destino): array
    {
        $yo = (string) tenant('id');
        $c = CruceEmpresas::en($destino, function () use ($yo) {
            $c = DB::table('convenio_interlinea')->where('tenant_origen_id', $yo)->where('tipo', 'ENTREGA')->first();

            return $c ? (array) $c + ['servicio' => DB::table('servicio')->where('id', $c->servicio_id)->value('nombre'),
                'limite_credito' => $c->cliente_id ? (float) DB::table('cliente')->where('id', $c->cliente_id)->value('limite_credito') : null] : null;
        });

        return ['empresa_id' => $destino->id, 'empresa' => $destino->name, 'estado' => $c['estado'] ?? null, 'ciudades' => json_decode($c['ciudades_destino'] ?? '[]', true) ?: [],
            'servicio' => $c['servicio'] ?? null, 'limite_credito' => $c['limite_credito'] ?? null, 'observaciones' => $c['observaciones'] ?? null];
    }

    private function enEnvioActivo(int $paqueteId): bool
    {
        return DB::table('envio_encadenado')->where('rol', 'ORIGEN')->whereIn('estado', ['SOLICITADO', 'ACEPTADO'])
            ->whereRaw('paquetes @> ?::jsonb', [json_encode([['paquete_id' => $paqueteId]])])->exists();
    }

    private function enOrigen(object $e, callable $fn): void
    {
        if ($t = Tenant::find($e->tenant_contraparte_id)) {
            CruceEmpresas::en($t, $fn);
        }
    }

    /** En la base de origen: aceptado, TRF en cada paquete y "En camino a su ciudad". */
    private function aceptadoEnOrigen(int $envioId, string $guiaDestino, string $numero, string $courier): void
    {
        DB::table('envio_encadenado')->where('id', $envioId)->update(['estado' => 'ACEPTADO', 'guia_contraparte_id' => $guiaDestino, 'guia_contraparte_numero' => $numero,
            'resuelto_en' => now()->format('Y-m-d H:i:s')]);
        $this->eventoEnOrigen($envioId, 'TRF', "Entregado a {$courier} (guía {$numero}): en camino a su ciudad");
        $paquetes = collect(json_decode((string) DB::table('envio_encadenado')->where('id', $envioId)->value('paquetes'), true));
        BoxPaquete::whereIn('id', $paquetes->pluck('paquete_id'))->update(['estado' => 'EN_CAMINO']);
    }

    private function eventoEnOrigen(int $envioId, string $estado, string $descripcion): void
    {
        $e = DB::table('envio_encadenado')->find($envioId);
        if (! $e) {
            return;
        }
        $paquetes = collect(json_decode($e->paquetes, true));
        foreach (Guia::whereIn('id', $paquetes->pluck('guia_id'))->get() as $g) {
            $anterior = $g->estado;
            foreach (Pieza::where('guia_id', $g->id)->get() as $p) {
                $g->eventos()->create(['pieza_id' => $p->id, 'estado' => $estado, 'ocurrido_en' => now(), 'user_id' => null, 'descripcion' => mb_substr($descripcion, 0, 200)]);
            }
            $g->update(['estado' => $estado]);
            GuiaStatusChanged::dispatch($g->fresh(), $anterior);
        }
        DB::table('envio_encadenado')->where('id', $envioId)->update(['ultimo_estado_contraparte' => $estado]);
        if ($estado === 'ENT') {
            BoxPaquete::whereIn('id', $paquetes->pluck('paquete_id'))->update(['estado' => 'ENTREGADO', 'entregado_en' => now()->format('Y-m-d H:i:s')]);
        }
    }

    private function eventosPublicos(array $guias, string $empresa): array
    {
        return DB::table('evento_tracking')->join('estado_tracking', 'estado_tracking.codigo', '=', 'evento_tracking.estado')
            ->whereIn('evento_tracking.guia_id', $guias)->where('estado_tracking.visible_publico', true)
            ->selectRaw("distinct on (evento_tracking.estado, date_trunc('minute', evento_tracking.ocurrido_en)) evento_tracking.estado, estado_tracking.nombre_publico,
                to_char(evento_tracking.ocurrido_en, 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') as ocurrido_en")
            ->orderByRaw("evento_tracking.estado, date_trunc('minute', evento_tracking.ocurrido_en)")->get()
            ->map(fn ($x) => ['empresa' => $empresa, 'estado' => $x->estado, 'nombre' => $x->nombre_publico, 'ocurrido_en' => $x->ocurrido_en])->all();
    }

    private function envioJson(object $e): array
    {
        $iso = fn ($v) => $v ? str_replace(' ', 'T', substr((string) $v, 0, 19)).'Z' : null;

        return [
            'id' => $e->id, 'rol' => $e->rol, 'empresa' => $e->contraparte_nombre, 'empresa_id' => $e->tenant_contraparte_id, 'estado' => $e->estado,
            'motivo_rechazo' => $e->motivo_rechazo, 'ciudad_destino' => $e->ciudad_destino, 'piezas' => (int) $e->piezas, 'peso_kg' => (float) $e->peso_kg,
            'quien_paga' => $e->quien_paga, 'destinatario' => json_decode($e->destinatario, true),
            'paquetes' => collect(json_decode($e->paquetes, true))->pluck('codigo')->values(),
            /** ORIGEN: la guía de la courier; DESTINO: la propia. */
            'guia_courier' => $e->rol === 'ORIGEN' ? $e->guia_contraparte_numero : ($e->guia_id ? Guia::whereKey($e->guia_id)->value('numero') : null),
            'ultimo_estado_courier' => $e->ultimo_estado_contraparte,
            'solicitado_en' => $iso($e->solicitado_en), 'resuelto_en' => $iso($e->resuelto_en),
            'hace_horas' => (int) floor((strtotime(now()->format('Y-m-d H:i:s')) - strtotime(substr((string) $e->solicitado_en, 0, 19))) / 3600),
        ];
    }
}
