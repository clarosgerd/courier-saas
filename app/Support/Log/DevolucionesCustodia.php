<?php

namespace App\Support\Log;

use App\Actions\CreateGuiaAction;
use App\Events\GuiaStatusChanged;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Tarea;
use App\Models\User;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-14 Devoluciones y custodia (F2).
 *
 * En devolución: los envíos que hay que devolver (intentos agotados según `operacion.intentos_max_entrega`
 * o rechazados por el destinatario) y los que ya vuelven, con el estado de su guía de retorno.
 * "Iniciar devolución" crea la guía de retorno al remitente (desde la sucursal donde está, enlazada a
 * la original, la paga el cliente: por cobrar o a su crédito) y la original pasa a DEV.
 *
 * En custodia: los no reclamados que se guardan en una sucursal: días en custodia, vencimiento
 * (`operacion.dias_custodia`, se puede prorrogar), cargo por almacenaje (`operacion.custodia_cargo_diario`
 * después de `operacion.custodia_dias_gratis`) y acción al vencer. Al vencer (comando diario), DEVOLVER
 * inicia la devolución sola; DESTRUIR y REMATAR quedan marcadas para que alguien lo confirme. El retiro
 * en sucursal es la entrega en ventanilla (ADM-20), que cierra la custodia.
 */
class DevolucionesCustodia
{
    public const ZONA = 'America/La_Paz';

    public const EN_SUCURSAL = ['ALD', 'ARR', 'NEN'];

    /** Envíos de la sucursal que hay que devolver (todavía sin guía de retorno). */
    public function porDevolver(int $s)
    {
        $max = (int) ParametrosEmpresa::valor('operacion', 'intentos_max_entrega');

        return Guia::with('sucursalOrigen:id,abreviatura')->where('sucursal_destino_id', $s)->where('estado', 'NEN')->where('es_retorno', false)
            ->where(fn ($q) => $q->where('intentos_entrega', '>=', $max)
                ->orWhereExists(fn ($w) => $w->from('intento_entrega as i')->join('motivo_no_entrega as m', 'm.id', '=', 'i.motivo_id')
                    ->whereColumn('i.guia_id', 'guia.id')->where('m.codigo', 'REH')))
            ->whereNotExists(fn ($w) => $w->from('guia as r')->whereColumn('r.guia_original_id', 'guia.id')->where('r.es_retorno', true)->where('r.estado', '<>', 'ANU'))
            ->orderBy('numero')->limit(200)->get();
    }

    /** Los que ya vuelven (original DEV) desde la sucursal, con su guía de retorno. */
    public function enDevolucion(int $s)
    {
        return Guia::where('estado', 'DEV')->where('sucursal_destino_id', $s)->orderByDesc('updated_at')->limit(200)->get()
            ->map(fn (Guia $g) => [$g, Guia::where('guia_original_id', $g->id)->where('es_retorno', true)->where('estado', '<>', 'ANU')->latest('created_at')->first()]);
    }

    public function custodias(int $s)
    {
        return DB::table('custodia')->join('guia', 'guia.id', '=', 'custodia.guia_id')->where('custodia.sucursal_id', $s)->where('custodia.estado', 'VIGENTE')
            ->orderBy('custodia.vence_en')->get(['custodia.*', 'guia.numero', 'guia.destinatario', 'guia.total_piezas']);
    }

    /** Días en custodia, días que faltan, vencida y cargo acumulado. */
    public static function calculo(object $c): array
    {
        $hoy = now()->setTimezone(self::ZONA)->startOfDay();
        $desde = Carbon::parse((string) $c->inicio)->setTimezone(self::ZONA)->startOfDay();
        $vence = Carbon::parse((string) $c->vence_en, self::ZONA)->startOfDay();
        $dias = (int) $desde->diffInDays($hoy);
        // Días gratis y tarifa: los de la empresa cuando entró a custodia.
        [$gratis, $diario] = [(int) $c->dias_gratis, (float) $c->tarifa_dia];

        return [
            'dias_en_custodia' => $dias, 'vence' => $vence->toDateString(),
            'dias_restantes' => (int) $hoy->diffInDays($vence, false), 'vencida' => $hoy->gt($vence),
            /** Por almacenaje, después de los días gratis. */
            'cargo_acumulado' => round(max(0, $dias - $gratis) * $diario, 2),
        ];
    }

    /** Pasar a custodia un envío que está en la sucursal: CUS, se retira en esa sucursal, vence en N días. */
    public function entrar(Guia $g, int $s, string $motivo, string $accion, User $u): int
    {
        if (! in_array($g->estado, self::EN_SUCURSAL, true) || ! in_array($s, [(int) $g->sucursal_destino_id, (int) $g->sucursal_retiro_id], true)) {
            throw ValidationException::withMessages(['guia' => "La guía {$g->numero} no está en esta sucursal para quedar en custodia (estado {$g->estado})."]);
        }
        if (DB::table('custodia')->where('guia_id', $g->id)->where('estado', 'VIGENTE')->exists()) {
            throw ValidationException::withMessages(['guia' => 'La guía ya está en custodia.']);
        }
        $vence = now()->setTimezone(self::ZONA)->addDays((int) ParametrosEmpresa::valor('operacion', 'dias_custodia'))->toDateString();

        return DB::transaction(function () use ($g, $s, $motivo, $accion, $u, $vence) {
            $id = DB::table('custodia')->insertGetId(['guia_id' => $g->id, 'sucursal_id' => $s, 'motivo' => $motivo, 'accion_al_vencer' => $accion,
                'inicio' => now()->toIso8601String(), 'vence_en' => $vence, 'estado' => 'VIGENTE', 'created_by' => $u->id,
                'dias_gratis' => (int) ParametrosEmpresa::valor('operacion', 'custodia_dias_gratis'),
                'tarifa_dia' => (float) ParametrosEmpresa::valor('operacion', 'custodia_cargo_diario')]);
            $this->eventos($g, 'CUS', $s, $u, "En custodia en la sucursal hasta el {$vence}");
            $g->update(['sucursal_retiro_id' => $g->sucursal_retiro_id ?: $s, 'sucursal_destino_id' => $s]);
            Tarea::where('guia_id', $g->id)->where('tipo', 'ENTREGA')->whereIn('estado', ['PENDIENTE', 'ASIGNADA', 'EN_CAMINO'])
                ->update(['estado' => 'CANCELADA', 'observaciones' => 'EN_CUSTODIA', 'cerrada_en' => now()->format('Y-m-d H:i:s')]);

            return $id;
        });
    }

    public function extender(object $c, int $dias, string $motivo): void
    {
        $this->exigirActiva($c);
        $vence = Carbon::parse((string) $c->vence_en)->addDays($dias)->toDateString();
        DB::table('custodia')->where('id', $c->id)->update(['vence_en' => $vence, 'prorrogas' => $c->prorrogas + 1,
            'observaciones' => trim(($c->observaciones ? $c->observaciones."\n" : '')."Prórroga de {$dias} días: {$motivo}")]);
    }

    /**
     * "Iniciar devolución": guía de retorno al remitente desde la sucursal donde está; la original queda DEV.
     */
    public function iniciarDevolucion(Guia $g, ?User $u, string $motivo): Guia
    {
        if ($g->es_retorno || ! in_array($g->estado, [...self::EN_SUCURSAL, 'CUS'], true)) {
            throw ValidationException::withMessages(['guia' => "La guía {$g->numero} no se puede devolver (estado {$g->estado})."]);
        }
        if (Guia::where('guia_original_id', $g->id)->where('es_retorno', true)->where('estado', '<>', 'ANU')->exists()) {
            throw ValidationException::withMessages(['guia' => 'La guía ya tiene una devolución.']);
        }
        $s = (int) $g->sucursal_destino_id;
        $ciudadActual = DB::table('branches')->join('ciudad', 'ciudad.id', '=', 'branches.ciudad_id')->where('branches.id', $s)->value('ciudad.nombre')
            ?? DB::table('ciudad')->where('id', $g->ciudad_destino_id)->value('nombre');
        $credito = DB::table('cliente')->where('id', $g->cliente_id)->value('modalidad_pago') === 'CREDITO';

        return DB::transaction(function () use ($g, $u, $motivo, $s, $ciudadActual, $credito) {
            $retorno = app(CreateGuiaAction::class)->handle([
                'canal' => 'MOSTRADOR', 'cliente_id' => $g->cliente_id, 'branch_id' => $s, 'servicio_id' => $g->servicio_id,
                'sender_name' => 'Devolución de la guía '.$g->numero, 'sender_phone' => $g->destinatario['telefono'] ?? '-', 'sender_address' => 'En la sucursal',
                'recipient_name' => $g->remitente['nombre'] ?? 'Remitente', 'recipient_phone' => $g->remitente['telefono'] ?? '-',
                'recipient_address' => $g->remitente['direccion'] ?? '-', 'direccion_entrega_id' => $g->direccion_recojo_id,
                'origin_city' => $ciudadActual, 'destination_city' => DB::table('ciudad')->where('id', $g->ciudad_origen_id)->value('nombre'),
                'piezas' => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->get()->map(fn ($p) => array_filter([
                    'peso_kg' => $p->peso_kg, 'largo_cm' => $p->largo_cm, 'ancho_cm' => $p->ancho_cm, 'alto_cm' => $p->alto_cm,
                    'tipo_embalaje' => $p->tipo_embalaje, 'descripcion' => 'Devolución de '.$p->codigo,
                ], fn ($v) => $v !== null))->all(),
                'modalidad_pago' => $credito ? 'CREDITO' : 'COLLECT',
                'descripcion' => mb_substr("Devolución al remitente de la guía {$g->numero}: {$motivo}", 0, 200),
                'permite_cambios_destinatario' => false, 'guia_original_id' => $g->id, 'es_retorno' => true,
            ]);
            $this->eventos($g, 'DEV', $s, $u, mb_substr("En devolución al remitente (guía {$retorno->numero}): {$motivo}", 0, 200));
            Tarea::where('guia_id', $g->id)->where('tipo', 'ENTREGA')->whereIn('estado', ['PENDIENTE', 'ASIGNADA', 'EN_CAMINO'])
                ->update(['estado' => 'CANCELADA', 'observaciones' => 'EN_DEVOLUCION', 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
            $this->cerrarCustodia($g, 'DEVUELTA', $u, "Devuelta con la guía {$retorno->numero}");

            return $retorno;
        });
    }

    /** Al vencer: DESTRUIR o REMATAR (lo confirma una persona): la guía se anula con el motivo. */
    public function cerrar(object $c, string $accion, User $u, ?string $obs): void
    {
        $this->exigirActiva($c);
        $g = Guia::findOrFail($c->guia_id);
        $texto = $accion === 'DESTRUIR' ? 'Destruida' : 'Rematada';
        DB::transaction(function () use ($g, $c, $accion, $u, $obs, $texto) {
            $this->eventos($g, 'ANU', $c->sucursal_id, $u, "{$texto} al vencer la custodia");
            $g->update(['anulada_motivo' => "{$texto} al vencer la custodia".($obs ? ": {$obs}" : '')]);
            $this->cerrarCustodia($g, $accion === 'DESTRUIR' ? 'DESTRUIDA' : 'REMATADA', $u, $obs);
        });
    }

    /** Cierra la custodia activa de una guía (retiro en ventanilla, devolución, destrucción) con el cargo final. */
    public function cerrarCustodia(Guia $g, string $estado, ?User $u, ?string $obs = null): void
    {
        $c = DB::table('custodia')->where('guia_id', $g->id)->where('estado', 'VIGENTE')->first();
        if (! $c) {
            return;
        }
        $cargo = self::calculo($c)['cargo_acumulado'];
        DB::table('custodia')->where('id', $c->id)->update(['estado' => $estado, 'cargo_cobrado' => $cargo, 'cerrada_en' => now()->format('Y-m-d H:i:s'),
            'cerrada_por' => $u?->id, 'observaciones' => trim(($c->observaciones ? $c->observaciones."\n" : '').($obs ?? ''))]);
        if ($cargo > 0) {
            $g->cargos()->create(['concepto' => 'ALMACENAJE', 'descripcion' => 'Almacenaje en custodia', 'importe' => $cargo]);
        }
    }

    /** Comando diario: las vencidas con DEVOLVER inician la devolución; el resto queda marcado como vencida. */
    public function vencer(): array
    {
        $hoy = now()->setTimezone(self::ZONA)->toDateString();
        $n = ['devueltas' => 0, 'por_confirmar' => 0];
        foreach (DB::table('custodia')->where('estado', 'VIGENTE')->where('vence_en', '<', $hoy)->get() as $c) {
            if ($c->accion_al_vencer === 'DEVOLVER') {
                $this->iniciarDevolucion(Guia::findOrFail($c->guia_id), null, 'Venció la custodia sin que la retiren');
                $n['devueltas']++;
            } else {
                $n['por_confirmar']++;
            }
        }

        return $n;
    }

    private function eventos(Guia $g, string $estado, int $s, ?User $u, string $descripcion): void
    {
        foreach (Pieza::where('guia_id', $g->id)->whereNotIn('estado', ['ENT', 'ANU'])->pluck('id') as $piezaId) {
            $g->eventos()->create(['pieza_id' => $piezaId, 'estado' => $estado, 'ocurrido_en' => now(), 'user_id' => $u?->id, 'sucursal_id' => $s, 'descripcion' => $descripcion]);
        }
        $anterior = $g->estado;
        $g->update(['estado' => $estado]);
        GuiaStatusChanged::dispatch($g->fresh(), $anterior);
    }

    private function exigirActiva(object $c): void
    {
        if ($c->estado !== 'VIGENTE') {
            throw ValidationException::withMessages(['custodia' => 'La custodia ya está cerrada ('.mb_strtolower($c->estado).').']);
        }
    }
}
