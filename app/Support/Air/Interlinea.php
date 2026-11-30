<?php

namespace App\Support\Air;

use App\Actions\Mostrador\AdmitirEnvioAction;
use App\Events\GuiaStatusChanged;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Contenedor;
use App\Models\Despacho;
use App\Models\Guia;
use App\Models\ManifiestoItem;
use App\Models\Pieza;
use App\Models\Tenant;
use App\Models\Transportista;
use App\Models\User;
use App\Models\Vuelo;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Interlínea courier → aerolínea, las dos en STAGE-CARGO (cada una con su base de datos).
 *
 * 1. El courier marca a la aerolínea en su transportista y pide el convenio (queda SOLICITADO en
 *    la aerolínea). La aerolínea lo aprueba atándolo a su cliente corporativo del courier, a
 *    crédito, y a un servicio aéreo (la tarifa). Sin convenio aprobado no pasa nada de carga.
 * 2. Cuando el courier da salida a un despacho con ese transportista, en la aerolínea se emite sola
 *    una AWB a crédito del courier: cada saca (o pieza suelta) es una pieza de la AWB con el mismo
 *    código de su etiqueta, entre los aeropuertos de las ciudades del despacho. De ahí sigue el
 *    flujo normal de StageAIR (planificación, ULD, manifiesto, llegada).
 * 3. Al despegar, las piezas del courier que van en esas sacas reciben el evento VUE en la base del
 *    courier (tracking encadenado sin redigitar). En destino, las sacas se entregan al mensajero del
 *    courier con su firma (AIR-07, pestaña Interlínea).
 *
 * Todo cruce a la otra base se hace fuera de transacciones y vuelve siempre a la empresa original.
 */
class Interlinea
{
    public function __construct(private AdmitirEnvioAction $admision) {}

    // ── Lado del courier ─────────────────────────────────────────────────────────────────────────

    /** Vincula el transportista con la aerolínea y le pide el convenio. */
    public function solicitar(Transportista $t, string $aerolinea): array
    {
        $destino = Tenant::where('slug', $aerolinea)->orWhere('id', $aerolinea)->first()
            ?? throw ValidationException::withMessages(['aerolinea' => 'No hay ninguna empresa con ese identificador en la plataforma.']);
        if ($destino->id === tenant('id')) {
            throw ValidationException::withMessages(['aerolinea' => 'No podés hacer interlínea con tu propia empresa.']);
        }
        $courier = ['courier_tenant_id' => (string) tenant('id'), 'courier_nombre' => mb_substr((string) (ParametrosEmpresa::valor('datos', 'razon_social') ?: tenant('name')), 0, 150),
            'courier_nit' => ParametrosEmpresa::valor('datos', 'nit'), 'courier_telefono' => ParametrosEmpresa::valor('datos', 'telefono')];
        $convenio = $this->en($destino, function () use ($courier) {
            $c = DB::table('convenio_interlinea')->where('courier_tenant_id', $courier['courier_tenant_id'])->first();
            if (! $c) {
                DB::table('convenio_interlinea')->insert($courier + ['estado' => 'SOLICITADO', 'solicitado_en' => now()->format('Y-m-d H:i:s')]);
            } elseif ($c->estado === 'RECHAZADO') {
                DB::table('convenio_interlinea')->where('id', $c->id)->update($courier + ['estado' => 'SOLICITADO', 'solicitado_en' => now()->format('Y-m-d H:i:s'),
                    'resuelto_en' => null, 'resuelto_por' => null]);
            }

            return DB::table('convenio_interlinea')->where('courier_tenant_id', $courier['courier_tenant_id'])->first();
        });
        $t->update(['tenant_vinculado_id' => $destino->id]);

        return $this->estadoJson($destino, $convenio);
    }

    /** Estado del convenio del transportista con su aerolínea (null si no está vinculado). */
    public function estado(Transportista $t): ?array
    {
        $destino = $t->tenant_vinculado_id ? Tenant::find($t->tenant_vinculado_id) : null;
        if (! $destino) {
            return null;
        }
        $yo = (string) tenant('id');

        return $this->estadoJson($destino, $this->en($destino, fn () => DB::table('convenio_interlinea')->where('courier_tenant_id', $yo)->first()));
    }

    /**
     * Salida de un despacho hacia una aerolínea vinculada: emite la AWB del otro lado.
     *
     * @return array{awb: string, guia_id: string}|null null si el transportista no es interlínea
     */
    public function despachar(Despacho $d): ?array
    {
        $t = Transportista::find($d->transportista_id);
        if (! $t?->tenant_vinculado_id) {
            return null;
        }
        $aerolinea = Tenant::find($t->tenant_vinculado_id) ?? throw ValidationException::withMessages(['despacho' => 'La aerolínea vinculada ya no existe en la plataforma.']);
        $carga = [
            'courier_tenant_id' => (string) tenant('id'), 'despacho_id' => $d->id, 'despacho_numero' => $d->numero,
            'origen' => Ciudad::whereKey(Branch::whereKey($d->sucursal_origen_id)->value('ciudad_id'))->value('codigo'),
            'destino' => Ciudad::whereKey(Branch::whereKey($d->sucursal_destino_id)->value('ciudad_id'))->value('codigo'),
            'items' => $this->itemsDelDespacho($d),
        ];
        if (! $carga['items']) {
            throw ValidationException::withMessages(['despacho' => 'El despacho está vacío.']);
        }

        return $this->en($aerolinea, fn () => $this->recibirDespacho($carga));
    }

    // ── Lado de la aerolínea ─────────────────────────────────────────────────────────────────────

    /** Aprobar: el cliente corporativo del courier (existente, o se crea con su NIT y una línea de crédito) y el servicio aéreo. */
    public function aprobar(int $convenioId, array $d, User $user): object
    {
        $c = DB::table('convenio_interlinea')->where('id', $convenioId)->first() ?? abort(404);
        $cliente = isset($d['cliente_id']) ? Cliente::findOrFail($d['cliente_id']) : Cliente::create([
            'tipo_persona' => 'CORPORATIVO', 'nombre' => $c->courier_nombre, 'razon_social' => $c->courier_nombre, 'nit' => $c->courier_nit,
            'celular' => $c->courier_telefono, 'canal_alta' => 'ADMIN', 'modalidad_pago' => 'CREDITO', 'limite_credito' => $d['limite_credito'] ?? 0,
        ]);
        if ($cliente->modalidad_pago !== 'CREDITO' || (float) $cliente->limite_credito <= 0) {
            throw ValidationException::withMessages(['cliente_id' => "{$cliente->nombre} no tiene crédito habilitado: la interlínea va a cuenta corriente."]);
        }
        DB::table('convenio_interlinea')->where('id', $c->id)->update(['estado' => 'APROBADO', 'cliente_id' => $cliente->id, 'servicio_id' => $d['servicio_id'],
            'resuelto_en' => now()->format('Y-m-d H:i:s'), 'resuelto_por' => $user->id, 'observaciones' => $d['observaciones'] ?? $c->observaciones]);

        return DB::table('convenio_interlinea')->where('id', $c->id)->first();
    }

    public function cambiarEstado(int $convenioId, string $estado, ?string $motivo, User $user): object
    {
        $c = DB::table('convenio_interlinea')->where('id', $convenioId)->first() ?? abort(404);
        $permitido = ['RECHAZADO' => ['SOLICITADO'], 'SUSPENDIDO' => ['APROBADO'], 'APROBADO' => ['SUSPENDIDO']];
        if (! in_array($c->estado, $permitido[$estado] ?? [], true)) {
            throw ValidationException::withMessages(['estado' => "El convenio está {$c->estado}: no pasa a {$estado}."]);
        }
        DB::table('convenio_interlinea')->where('id', $c->id)->update(['estado' => $estado, 'resuelto_en' => now()->format('Y-m-d H:i:s'),
            'resuelto_por' => $user->id, 'observaciones' => $motivo ?? $c->observaciones]);

        return DB::table('convenio_interlinea')->where('id', $c->id)->first();
    }

    /** Datos de interlínea de una AWB (para marcarla en la planificación), o null. */
    public static function deGuia(string $guiaId): ?array
    {
        $e = DB::table('interlinea_envio')->join('convenio_interlinea', 'convenio_interlinea.id', '=', 'interlinea_envio.convenio_id')
            ->where('interlinea_envio.guia_id', $guiaId)->first(['convenio_interlinea.courier_nombre', 'convenio_interlinea.courier_tenant_id',
                'interlinea_envio.despacho_numero', 'interlinea_envio.items', 'interlinea_envio.estado']);

        return $e ? ['courier' => $e->courier_nombre, 'courier_tenant_id' => $e->courier_tenant_id, 'despacho' => (int) $e->despacho_numero,
            'sacas' => count(json_decode($e->items, true) ?? []), 'estado' => $e->estado] : null;
    }

    /** "Marcar despegue": VUE en la base del courier para las piezas que van en sus sacas. */
    public function propagarDespegue(Vuelo $v, array $guiaIds): int
    {
        $envios = DB::table('interlinea_envio')->whereIn('guia_id', $guiaIds)->get();
        $aerolinea = (string) (tenant('name') ?? tenant('id'));
        $ruta = Branch::whereKey($v->origen_id)->value('abreviatura').' → '.Branch::whereKey($v->destino_id)->value('abreviatura');
        $n = 0;
        foreach ($envios->groupBy('courier_tenant_id') as $courierId => $lista) {
            $courier = Tenant::find($courierId);
            if (! $courier) {
                continue;
            }
            $piezas = $lista->flatMap(fn ($e) => collect(json_decode($e->items, true))->flatMap(fn ($i) => $i['piezas']))->unique()->values()->all();
            $despachos = $lista->pluck('despacho_id')->all();
            $n += $this->en($courier, fn () => $this->eventoEnCourier($piezas, $despachos, 'VUE', "Vuelo {$v->numero_vuelo} {$ruta} ({$aerolinea})"));
        }

        return $n;
    }

    /** AIR-07 Interlínea: AWB interlínea del aeropuerto todavía sin entregar al courier. */
    public function porEntregar(int $sucursalId): array
    {
        return DB::table('interlinea_envio')->join('guia', 'guia.id', '=', 'interlinea_envio.guia_id')
            ->join('convenio_interlinea', 'convenio_interlinea.id', '=', 'interlinea_envio.convenio_id')
            ->where('guia.sucursal_destino_id', $sucursalId)->where('interlinea_envio.estado', 'PENDIENTE')
            ->orderBy('interlinea_envio.id')->get(['interlinea_envio.*', 'convenio_interlinea.courier_nombre'])
            ->map(fn ($e) => $this->envioJson($e))->values()->all();
    }

    /** Entregar las sacas al mensajero del courier: tienen que estar todas recibidas y leídas. */
    public function entregar(Guia $g, array $d, ?string $firma, User $user): array
    {
        $e = DB::table('interlinea_envio')->where('guia_id', $g->id)->first() ?? throw ValidationException::withMessages(['guia' => 'No es una AWB de interlínea.']);
        if ($e->estado === 'ENTREGADA') {
            throw ValidationException::withMessages(['guia' => 'Ya se entregó al courier.']);
        }
        if ($g->estado !== 'ALD') {
            throw ValidationException::withMessages(['guia' => "Las sacas todavía no están recibidas completas en el aeropuerto (estado {$g->estado})."]);
        }
        $codigos = Pieza::where('guia_id', $g->id)->pluck('codigo')->map(fn ($c) => mb_strtoupper($c))->sort()->values()->all();
        $leidas = collect($d['sacas'])->map(fn ($c) => mb_strtoupper(trim($c)))->unique()->sort()->values()->all();
        if ($leidas !== $codigos) {
            $faltan = array_values(array_diff($codigos, $leidas));
            $sobran = array_values(array_diff($leidas, $codigos));
            throw ValidationException::withMessages(['sacas' => trim(($faltan ? 'Falta leer: '.implode(', ', $faltan).'. ' : '').($sobran ? 'No son de esta AWB: '.implode(', ', $sobran).'.' : ''))]);
        }
        DB::transaction(function () use ($g, $e, $d, $firma, $user) {
            $anterior = $g->estado;
            foreach (Pieza::where('guia_id', $g->id)->get() as $p) {
                $g->eventos()->create(['pieza_id' => $p->id, 'estado' => 'ENT', 'ocurrido_en' => now(), 'user_id' => $user->id, 'sucursal_id' => $g->sucursal_destino_id,
                    'descripcion' => "Entregada al courier (interlínea): {$d['receptor_nombre']}", 'referencia' => $firma ? ['signature_url' => $firma] : null]);
            }
            $g->update(['estado' => 'ENT']);
            GuiaStatusChanged::dispatch($g->fresh(), $anterior);
            DB::table('interlinea_envio')->where('id', $e->id)->update(['estado' => 'ENTREGADA', 'entregado_a' => $d['receptor_nombre'], 'entregado_doc' => $d['receptor_doc'],
                'firma_url' => $firma, 'entregado_en' => now()->format('Y-m-d H:i:s'), 'entregado_por' => $user->id]);
        });

        return $this->envioJson(DB::table('interlinea_envio')->join('convenio_interlinea', 'convenio_interlinea.id', '=', 'interlinea_envio.convenio_id')
            ->where('interlinea_envio.id', $e->id)->first(['interlinea_envio.*', 'convenio_interlinea.courier_nombre']));
    }

    public static function convenioJson(object $c): array
    {
        return [
            'id' => $c->id, 'courier_tenant_id' => $c->courier_tenant_id, 'courier' => $c->courier_nombre, 'nit' => $c->courier_nit, 'telefono' => $c->courier_telefono,
            'estado' => $c->estado, 'cliente_id' => $c->cliente_id, 'servicio_id' => $c->servicio_id, 'observaciones' => $c->observaciones,
            'solicitado_en' => $c->solicitado_en ? str_replace(' ', 'T', substr((string) $c->solicitado_en, 0, 19)).'Z' : null,
            'resuelto_en' => $c->resuelto_en ? str_replace(' ', 'T', substr((string) $c->resuelto_en, 0, 19)).'Z' : null,
        ];
    }

    // ── Internos ─────────────────────────────────────────────────────────────────────────────────

    /** Lo que se recibe en la aerolínea: valida el convenio y emite la AWB a crédito. */
    private function recibirDespacho(array $carga): array
    {
        $c = DB::table('convenio_interlinea')->where('courier_tenant_id', $carga['courier_tenant_id'])->first();
        if (! $c || $c->estado !== 'APROBADO') {
            throw ValidationException::withMessages(['transportista' => tenant('name').' no tiene aprobado el convenio de interlínea con tu empresa'.($c ? " (está {$c->estado})." : '.')]);
        }
        if ($e = DB::table('interlinea_envio')->where('courier_tenant_id', $c->courier_tenant_id)->where('despacho_id', $carga['despacho_id'])->first()) {
            $g = Guia::findOrFail($e->guia_id);

            return ['awb' => AceptacionAerea::awb($g), 'guia_id' => $g->id];
        }
        $aeropuerto = fn (?string $ciudad, string $campo) => Branch::where('tipo', 'AEROPUERTO')->where('activa', true)
            ->whereIn('ciudad_id', Ciudad::where('codigo', $ciudad)->select('id'))->orderBy('id')->first()
            ?? throw ValidationException::withMessages([$campo => tenant('name')." no opera un aeropuerto en {$ciudad}."]);
        $origen = $aeropuerto($carga['origen'], 'sucursal_origen_id');
        $destino = $aeropuerto($carga['destino'], 'sucursal_destino_id');
        $agente = User::find($c->resuelto_por) ?? User::orderBy('id')->firstOrFail();
        Auth::setUser($agente);
        $r = $this->admision->admitir([
            'cliente_id' => $c->cliente_id, 'servicio_id' => $c->servicio_id, 'modalidad_pago' => 'CREDITO', 'retira_en_sucursal_id' => $destino->id,
            'destinatario' => ['nombre' => $c->courier_nombre, 'celular' => (string) ($c->courier_telefono ?? ''), 'documento' => $c->courier_nit,
                'direccion' => "Retira en {$destino->name} (interlínea)"],
            'piezas' => array_map(fn ($i) => ['codigo_interlinea' => $i['codigo'], 'peso_kg' => $i['peso_kg'], 'descripcion' => $i['tipo'] === 'SACA' ? "Saca {$i['codigo']}" : "Pieza {$i['codigo']}"], $carga['items']),
            'guia_extra' => ['tipo' => 'AWB', 'awb_prefijo' => (string) ParametrosEmpresa::valor('aereo', 'awb_prefijo'), 'tipo_carga' => 'PAQ',
                'descripcion' => mb_substr("Interlínea {$c->courier_nombre}: despacho {$carga['despacho_numero']} (".count($carga['items']).' bultos)', 0, 200)],
        ], $origen, $agente);
        DB::table('interlinea_envio')->insert(['convenio_id' => $c->id, 'courier_tenant_id' => $c->courier_tenant_id, 'despacho_id' => $carga['despacho_id'],
            'despacho_numero' => $carga['despacho_numero'], 'guia_id' => $r['guia']->id, 'items' => json_encode($carga['items']), 'created_at' => now()->format('Y-m-d H:i:s')]);

        return ['awb' => AceptacionAerea::awb($r['guia']), 'guia_id' => $r['guia']->id];
    }

    /** Sacas cerradas y piezas sueltas del despacho, con las piezas del courier que lleva cada una. */
    private function itemsDelDespacho(Despacho $d): array
    {
        $items = ManifiestoItem::whereIn('manifiesto_id', $d->manifiestos()->pluck('manifiesto.id'))->where('estado', '<>', 'SOBRANTE')->get();
        $sacas = $items->whereNotNull('contenedor_id')->map(function ($i) {
            $c = Contenedor::find($i->contenedor_id);
            $piezas = Pieza::where('contenedor_id', $c->id)->get(['id', 'peso_kg']);

            return ['codigo' => $c->codigo, 'tipo' => 'SACA', 'peso_kg' => round((float) ($c->peso_kg ?: $piezas->sum('peso_kg')) ?: 0.1, 2), 'piezas' => $piezas->pluck('id')->all()];
        });
        $sueltas = $items->whereNotNull('pieza_id')->map(function ($i) {
            $p = Pieza::find($i->pieza_id);

            return ['codigo' => $p->codigo, 'tipo' => 'PIEZA', 'peso_kg' => round((float) $p->peso_kg ?: 0.1, 2), 'piezas' => [$p->id]];
        });

        return $sacas->concat($sueltas)->values()->all();
    }

    /** En la base del courier: el evento para sus piezas (sin usuario: lo hizo la aerolínea). */
    private function eventoEnCourier(array $piezaIds, array $despachoIds, string $estado, string $descripcion): int
    {
        $origen = Despacho::whereIn('id', $despachoIds)->pluck('sucursal_origen_id', 'id');
        $piezas = Pieza::with('guia')->whereIn('id', $piezaIds)->get();
        foreach ($piezas as $p) {
            $p->guia->eventos()->create(['pieza_id' => $p->id, 'estado' => $estado, 'ocurrido_en' => now(), 'user_id' => null,
                'sucursal_id' => $origen->first(), 'descripcion' => $descripcion]);
        }
        foreach ($piezas->pluck('guia')->unique('id') as $g) {
            $anterior = $g->estado;
            if ($anterior !== $estado && ! Pieza::where('guia_id', $g->id)->where('estado', '<>', $estado)->exists()) {
                $g->update(['estado' => $estado]);
                GuiaStatusChanged::dispatch($g->fresh(), $anterior);
            }
        }

        return $piezas->count();
    }

    private function envioJson(object $e): array
    {
        $g = Guia::find($e->guia_id);
        $piezas = Pieza::where('guia_id', $e->guia_id)->get(['codigo', 'estado']);

        return [
            'guia_id' => $e->guia_id, 'awb' => $g ? AceptacionAerea::awb($g) : null, 'estado_awb' => $g?->estado, 'courier' => $e->courier_nombre,
            'despacho' => (int) $e->despacho_numero, 'estado' => $e->estado,
            'sacas' => $piezas->map(fn ($p) => ['codigo' => $p->codigo, 'recibida' => ! in_array($p->estado, ['VUE', 'ARR', 'REC', 'ALO', 'CON'], true)])->values(),
            /** Recibidas completas en el aeropuerto: se pueden entregar al mensajero del courier. */
            'lista_para_entregar' => $g?->estado === 'ALD',
            'entregado_a' => $e->entregado_a, 'entregado_en' => $e->entregado_en ? str_replace(' ', 'T', substr((string) $e->entregado_en, 0, 19)).'Z' : null,
        ];
    }

    private function estadoJson(Tenant $aerolinea, ?object $c): array
    {
        return ['aerolinea_id' => $aerolinea->id, 'aerolinea' => $aerolinea->name, 'estado' => $c?->estado, 'observaciones' => $c?->observaciones];
    }

    /** Ejecuta en otra empresa y vuelve siempre a la original (también si falla). */
    private function en(Tenant $t, callable $fn): mixed
    {
        $original = tenant();
        $usuario = Auth::user();
        tenancy()->initialize($t);
        try {
            Auth::forgetUser();

            return $fn();
        } finally {
            $original ? tenancy()->initialize($original) : tenancy()->end();
            $usuario ? Auth::setUser($usuario) : Auth::forgetUser();
        }
    }
}
