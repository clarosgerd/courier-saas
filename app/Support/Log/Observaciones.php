<?php

namespace App\Support\Log;

use App\Jobs\GenerateGuiaLabel;
use App\Jobs\SendWhatsAppPlantilla;
use App\Models\CuentaCorrienteMov;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Pieza;
use App\Models\User;
use App\Support\Calendario\Calendario;
use App\Support\Tarifas\TarifaResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * MSG-19 Observar envío y LOG-17 Envíos observados y división de guías.
 *
 * El mensajero (al recoger o al descargar), la oficina (al recibir) o el mostrador avisan que un envío
 * está mal confeccionado: contenido solo terrestre, tipo de envío o categoría incorrectos, peso o
 * medidas distintos, embalaje inadecuado, contenido prohibido, dañado u otro, con foto. En la bandeja
 * se resuelve antes de que salga de la oficina de origen:
 * - Dividir la guía: las piezas marcadas pasan a una guía nueva (con otro tipo de envío), ambas con
 *   su tarifa nueva y la diferencia a cobrar o devolver; stickers nuevos y WhatsApp al cliente con
 *   los dos números.
 * - Reclasificar la guía completa (todas sus piezas cambian de tipo de envío).
 * - Sin cambios (con motivo), retener o devolver al remitente.
 * Si la guía ya salió de origen, la división y la reclasificación quedan bloqueadas.
 */
class Observaciones
{
    public const TIPOS = [
        'CONTENIDO_SOLO_TERRESTRE' => 'Contenido solo terrestre', 'TIPO_ENVIO_INCORRECTO' => 'Tipo de envío o categoría incorrectos',
        'PESO_O_MEDIDAS' => 'Peso o medidas distintos', 'EMBALAJE_INADECUADO' => 'Embalaje inadecuado', 'CONTENIDO_PROHIBIDO' => 'Contenido prohibido',
        'DANADO' => 'Dañado', 'OTRO' => 'Otro',
    ];

    /** Estados de la guía en los que todavía se puede dividir o reclasificar (no salió de origen). */
    public const EN_ORIGEN = ['PRE', 'RAS', 'REC', 'ALO'];

    public function __construct(private TarifaResolver $tarifas) {}

    public function crear(Pieza $p, string $origen, string $tipo, string $detalle, ?UploadedFile $foto, User $u, ?int $minidespachoId = null, ?UploadedFile $notaVoz = null): object
    {
        $id = DB::table('observacion_envio')->insertGetId([
            'guia_id' => $p->guia_id, 'pieza_id' => $p->id, 'origen' => $origen, 'minidespacho_id' => $minidespachoId, 'tipo' => $tipo, 'detalle' => $detalle,
            'foto_url' => $foto?->store("observaciones/{$p->guia_id}", 'local'), 'nota_voz_url' => $notaVoz?->store("observaciones/{$p->guia_id}", 'local'),
            'reportada_por' => $u->id, 'reportada_en' => now()->format('Y-m-d H:i:s'),
        ]);

        return $this->obtener($id);
    }

    public function obtener(int $id): object
    {
        return DB::table('observacion_envio')->find($id) ?? abort(404);
    }

    /** La bandeja (abiertas primero). */
    public function bandeja(?int $sucursalId, ?string $tipo, ?string $estado): Collection
    {
        return DB::table('observacion_envio as o')->join('guia', 'guia.id', '=', 'o.guia_id')
            ->when($sucursalId, fn ($q, $s) => $q->where('guia.sucursal_origen_id', $s))
            ->when($tipo, fn ($q, $t) => $q->where('o.tipo', $t))
            ->when($estado, fn ($q, $e) => $q->where('o.estado', $e))
            ->orderByRaw("o.estado = 'ABIERTA' desc")->orderBy('o.reportada_en')->limit(300)->get(['o.*'])
            ->map(fn ($o) => $this->json($o));
    }

    /** Vista previa "Antes → Después" de una división (sin guardar). */
    public function previsualizar(Guia $g, array $piezaIds, ?string $tipoEnvio): array
    {
        [$quedan, $mueven] = $this->separar($g, $piezaIds);
        $antes = $this->importe($g, $g->piezas);
        $original = $this->importe($g, $quedan);
        $nueva = $this->importe($g, $mueven->map(fn ($p) => (clone $p)->forceFill(['tipo_envio' => $tipoEnvio ?? $p->tipo_envio])), false);

        return [
            'antes' => ['guia' => $g->numero, 'piezas' => $g->piezas->count(), 'total' => $antes],
            'despues' => [
                'original' => ['guia' => $g->numero, 'piezas' => $quedan->count(), 'tipo_envio' => $quedan->pluck('tipo_envio')->unique()->values(), 'total' => $original],
                'nueva' => ['guia' => null, 'piezas' => $mueven->count(), 'tipo_envio' => $tipoEnvio ?? $mueven->first()->tipo_envio, 'total' => $nueva],
            ],
            /** Positivo: a cobrar al cliente; negativo: a devolver. */
            'diferencia' => round($original + $nueva - $antes, 2),
        ];
    }

    /** "Dividir guía": crea la guía nueva con las piezas marcadas. Devuelve [original, nueva, diferencia]. */
    public function dividir(Guia $g, array $piezaIds, ?string $tipoEnvio, string $motivo, User $u, ?object $obs = null): array
    {
        $this->exigirEnOrigen($g);
        $vista = $this->previsualizar($g, $piezaIds, $tipoEnvio);
        [$quedan, $mueven] = $this->separar($g, $piezaIds);

        $nueva = DB::transaction(function () use ($g, $quedan, $mueven, $tipoEnvio, $motivo, $u, $obs, $vista) {
            $n = $g->replicate(['numero', 'digito_verif', 'label_path', 'label_generated_at', 'external_order_id', 'external_platform', 'manifest_id', 'settlement_id']);
            $n->fill(['total_piezas' => $mueven->count(), 'descripcion' => "División de la guía {$g->numero}: {$motivo}", 'created_by' => $u->id,
                'modalidad_pago' => $g->modalidad_pago === 'COD' ? 'PREPAGO' : $g->modalidad_pago, 'monto_cod' => 0, 'asegurado' => false, 'importe_seguro' => 0,
                'valor_declarado' => 0, 'modo_transporte' => null]);
            $n->dividida_de_id = $g->id;
            $n->save();

            // Mover (y cambiar el tipo de envío) en una sola sentencia; después renumerar las dos guías.
            DB::table('pieza')->whereIn('id', $mueven->pluck('id'))->update(['guia_id' => $n->id, ...($tipoEnvio ? ['tipo_envio' => $tipoEnvio] : [])]);
            $this->renumerar($g->fresh());
            $this->renumerar($n->fresh());
            $g->update(['total_piezas' => $quedan->count()]);
            $this->recalcular($g->fresh('piezas'));
            $this->recalcular($n->fresh('piezas'), false);
            DB::table('solicitud_recojo_guia')->where('guia_id', $g->id)->get()
                ->each(fn ($s) => DB::table('solicitud_recojo_guia')->insertOrIgnore(['solicitud_id' => $s->solicitud_id, 'guia_id' => $n->id]));
            foreach (Pieza::where('guia_id', $n->id)->get() as $p) {
                $n->eventos()->create(['pieza_id' => $p->id, 'estado' => $p->estado, 'ocurrido_en' => now(), 'user_id' => $u->id,
                    'sucursal_id' => $g->sucursal_origen_id, 'descripcion' => "Envío dividido de la guía {$g->numero}"]);
            }
            DB::table('ajuste_guia')->insert(['guia_id' => $g->id, 'tipo' => 'OTRO', 'valor_anterior' => json_encode(['importe_total' => $vista['antes']['total'], 'piezas' => $vista['antes']['piezas']]),
                'valor_nuevo' => json_encode(['dividida' => true, 'guia_nueva' => $n->numero, 'motivo' => $motivo, 'importe_original' => $vista['despues']['original']['total'],
                    'importe_nueva' => $vista['despues']['nueva']['total']]), 'diferencia_importe' => $vista['diferencia'], 'registrado_por' => $u->id,
                'registrado_en' => now()->format('Y-m-d H:i:s')]);
            if ($obs) {
                $this->resolver($obs, 'DIVIDIDA', $u, $motivo, $n->id);
            }
            $cobros = $this->conciliar($g->fresh(), $n->fresh(), (float) $vista['antes']['total'], $u, "división de la guía {$g->numero}");

            return [$n, $cobros];
        });
        [$nueva, $cobros] = $nueva;
        GenerateGuiaLabel::dispatch($g->fresh())->afterCommit();
        GenerateGuiaLabel::dispatch($nueva->fresh())->afterCommit();
        if ($celular = $g->remitente['telefono'] ?? $g->remitente['celular'] ?? null) {
            SendWhatsAppPlantilla::dispatch($celular, 'plantilla_guia_dividida', [(string) $g->numero, (string) $nueva->numero, $motivo]);
            if ($obs) {
                DB::table('observacion_envio')->where('id', $obs->id)->update(['cliente_notificado_en' => now()->format('Y-m-d H:i:s')]);
            }
        }

        return ['original' => $g->fresh('piezas'), 'nueva' => $nueva->fresh('piezas'), 'diferencia' => $vista['diferencia'], 'cobros' => $cobros];
    }

    /** Reclasificar la guía completa: todas sus piezas pasan a otro tipo de envío. */
    public function reclasificar(Guia $g, string $tipoEnvio, string $motivo, User $u, ?object $obs = null): array
    {
        $this->exigirEnOrigen($g);
        $antes = (float) $g->importe_total;

        return DB::transaction(function () use ($g, $tipoEnvio, $motivo, $u, $obs, $antes) {
            // En dos pasos: la regla de la base no deja mezclar aéreo y terrestre mientras cambian una por una.
            DB::table('pieza')->where('guia_id', $g->id)->update(['tipo_envio' => null]);
            DB::table('pieza')->where('guia_id', $g->id)->update(['tipo_envio' => $tipoEnvio]);
            $this->recalcular($g->fresh('piezas'));
            $g = $g->fresh('piezas');
            if ($obs) {
                $this->resolver($obs, 'RECLASIFICADA', $u, $motivo);
            }
            $cobros = $this->conciliar($g, null, $antes, $u, "reclasificación de la guía {$g->numero}");

            return ['guia' => $g, 'diferencia' => round((float) $g->importe_total - $antes, 2), 'cobros' => $cobros];
        });
    }

    /** Sin cambios, retener o devolver al remitente. */
    public function cerrar(object $obs, string $resolucion, string $motivo, User $u): object
    {
        $obs->estado === 'ABIERTA' ?: throw ValidationException::withMessages(['observacion' => 'La observación ya está resuelta.']);
        if ($resolucion === 'RETENIDA') {
            $this->exigirRetenible(Guia::findOrFail($obs->guia_id));
        }
        DB::transaction(function () use ($obs, $resolucion, $motivo, $u) {
            if ($resolucion === 'RETENIDA') {
                Guia::whereKey($obs->guia_id)->update(['retenida_en' => now()->format('Y-m-d H:i:s'), 'retenida_motivo' => mb_substr($motivo, 0, 300), 'retenida_por' => $u->id]);
            }
            if ($resolucion === 'DEVUELTA') {
                $g = Guia::findOrFail($obs->guia_id);
                $this->exigirEnOrigen($g);
                foreach ($g->piezas as $p) {
                    $g->eventos()->create(['pieza_id' => $p->id, 'estado' => 'DEV', 'ocurrido_en' => now(), 'user_id' => $u->id, 'sucursal_id' => $g->sucursal_origen_id,
                        'descripcion' => "Devuelto al remitente (envío observado): {$motivo}"]);
                }
                DB::table('pieza')->where('guia_id', $g->id)->update(['estado' => 'DEV']);
                $g->update(['estado' => 'DEV']);
            }
            $this->resolver($obs, $resolucion, $u, $motivo);
        });

        return $this->obtener($obs->id);
    }

    /** "Liberar": la guía retenida vuelve a poder viajar (con motivo; queda en su historial). */
    public function liberar(Guia $g, string $motivo, User $u): Guia
    {
        $g->retenida_en ?: throw ValidationException::withMessages(['guia' => "La guía {$g->numero} no está retenida."]);
        DB::transaction(function () use ($g, $motivo, $u) {
            activity()->performedOn($g)->causedBy($u)->withProperties(['retenida_en' => Calendario::local($g->getRawOriginal('retenida_en')),
                'retenida_motivo' => $g->retenida_motivo, 'motivo' => $motivo])->log('Guía liberada (envío observado retenido)');
            $g->update(['retenida_en' => null, 'retenida_motivo' => null, 'retenida_por' => null]);
        });

        return $g->fresh();
    }

    /** Las guías retenidas (de la sucursal de origen), con cuánto hace y la observación que las retuvo. */
    public function retenidas(?int $sucursalId): Collection
    {
        return Guia::whereNotNull('retenida_en')->when($sucursalId, fn ($q) => $q->where('sucursal_origen_id', $sucursalId))->orderBy('retenida_en')->limit(300)->get()
            ->map(fn (Guia $g) => [
                'guia' => ['id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado], 'motivo' => $g->retenida_motivo,
                'retenida_en' => Calendario::local($g->getRawOriginal('retenida_en')),
                'dias' => (int) floor((strtotime(now()->format('Y-m-d H:i:s')) - strtotime(substr((string) $g->getRawOriginal('retenida_en'), 0, 19))) / 86400),
                'retenida_por' => DB::table('users')->where('id', $g->retenida_por)->value('name'),
                'observacion_id' => DB::table('observacion_envio')->where('guia_id', $g->id)->where('resolucion', 'RETENIDA')->latest('id')->value('id'),
            ]);
    }

    /** Solo se retiene en origen y con las piezas sueltas (no dentro de un contenedor ni de un manifiesto que viaja). */
    private function exigirRetenible(Guia $g): void
    {
        $this->exigirEnOrigen($g);
        $metida = DB::table('pieza')->where('guia_id', $g->id)->whereNotNull('contenedor_id')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('contenedor')->whereColumn('contenedor.id', 'pieza.contenedor_id')->whereIn('contenedor.estado', ['ABIERTO', 'CERRADO']))
            ->value('contenedor_id');
        $manifestada = DB::table('manifiesto_item as mi')->join('pieza', 'pieza.id', '=', 'mi.pieza_id')->join('manifiesto as m', 'm.id', '=', 'mi.manifiesto_id')
            ->where('pieza.guia_id', $g->id)->where('mi.estado', '<>', 'SOBRANTE')->whereIn('m.estado', Despachos::MANIFIESTO_ACTIVO)->value('m.numero');
        if ($metida || $manifestada) {
            throw ValidationException::withMessages(['resolucion' => $metida
                ? 'Sacá las piezas del contenedor '.DB::table('contenedor')->where('id', $metida)->value('codigo').' antes de retener la guía.'
                : "Sacá las piezas del manifiesto {$manifestada} antes de retener la guía."]);
        }
    }

    public function json(object $o, bool $detalle = false): array
    {
        $g = DB::table('guia')->leftJoin('cliente', 'cliente.id', '=', 'guia.cliente_id')->where('guia.id', $o->guia_id)
            ->first(['guia.id', 'guia.numero', 'guia.estado', 'guia.sucursal_origen_id', 'cliente.nombre as cliente']);
        $min = (int) floor((strtotime(now()->format('Y-m-d H:i:s')) - strtotime(substr((string) $o->reportada_en, 0, 19))) / 60);

        return [
            'id' => $o->id, 'guia' => ['id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado], 'pieza' => $o->pieza_id ? DB::table('pieza')->where('id', $o->pieza_id)->value('codigo') : null,
            'pieza_id' => $o->pieza_id, 'tipo' => $o->tipo, 'tipo_nombre' => self::TIPOS[$o->tipo] ?? $o->tipo, 'origen' => $o->origen,
            'reportada_por' => DB::table('users')->where('id', $o->reportada_por)->value('name'), 'cliente' => $g->cliente, 'minutos' => $min,
            'reportada_en' => Calendario::local($o->reportada_en), 'detalle' => $o->detalle,
            'foto_url' => $o->foto_url ? url("/api/log/observaciones/{$o->id}/foto") : null,
            'nota_voz_url' => $o->nota_voz_url ? url("/api/log/observaciones/{$o->id}/nota-voz") : null,
            'estado' => $o->estado, 'resolucion' => $o->resolucion, 'motivo_resolucion' => $o->motivo_resolucion,
            'guia_nueva' => $o->guia_nueva_id ? DB::table('guia')->where('id', $o->guia_nueva_id)->first(['id', 'numero']) : null,
            /** La guía ya salió de la oficina de origen: no se puede dividir ni reclasificar. */
            'division_bloqueada' => ! in_array($g->estado, self::EN_ORIGEN, true),
            ...($detalle ? ['piezas' => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->get()->map(fn (Pieza $p) => [
                'id' => $p->id, 'codigo' => $p->codigo, 'nro_pieza' => $p->nro_pieza, 'tipo_envio' => $p->tipo_envio, 'categoria' => $p->categoria,
                'peso_kg' => (float) $p->peso_kg, 'contenido' => $p->descripcion, 'observada' => $p->id === $o->pieza_id])->values()] : []),
        ];
    }

    public static function archivo(?string $ruta)
    {
        return Storage::disk('local')->response($ruta ?? abort(404));
    }

    // ---- interno ---------------------------------------------------------------------------

    private function resolver(object $obs, string $resolucion, User $u, string $motivo, ?string $guiaNueva = null): void
    {
        DB::table('observacion_envio')->where('id', $obs->id)->update(['estado' => 'RESUELTA', 'resolucion' => $resolucion, 'motivo_resolucion' => $motivo,
            'guia_nueva_id' => $guiaNueva, 'resuelta_por' => $u->id, 'resuelta_en' => now()->format('Y-m-d H:i:s')]);
    }

    /** @return array{Collection<int, Pieza>, Collection<int, Pieza>} [las que quedan, las que se mueven] */
    private function separar(Guia $g, array $piezaIds): array
    {
        $g->loadMissing('piezas');
        $mueven = $g->piezas->whereIn('id', $piezaIds)->values();
        if ($mueven->isEmpty() || $mueven->count() !== count(array_unique($piezaIds))) {
            throw ValidationException::withMessages(['piezas' => "Las piezas indicadas no son de la guía {$g->numero}."]);
        }
        if ($mueven->count() === $g->piezas->count()) {
            throw ValidationException::withMessages(['piezas' => 'No se pueden mover todas las piezas: reclasificá la guía completa.']);
        }

        return [$g->piezas->whereNotIn('id', $piezaIds)->values(), $mueven];
    }

    /** Flete + recargos (y el seguro, si queda en esta guía) con las piezas dadas. */
    private function importe(Guia $g, Collection $piezas, bool $conSeguro = true): float
    {
        $c = $this->tarifas->resolve((clone $g)->setRelation('piezas', $piezas->values()));

        return round($c['flete'] + $c['recargos'] + ($conSeguro ? (float) $g->importe_seguro : 0), 2);
    }

    /**
     * La plata después de dividir o reclasificar (el importe de la guía cambió):
     *
     * - A crédito: la cuenta corriente se ajusta (AJUSTE por la diferencia de la original y CARGO de
     *   la nueva).
     * - Ya pagada (prepago o el flete de un contra entrega): lo pagado de más en la original pasa a la
     *   nueva (el pago se parte, sin tocar la caja ni la factura); lo que falte queda "por cobrar" y se
     *   cobra al entregar (ventanilla o mensajero); lo que sobre queda como saldo a favor del cliente
     *   en su cuenta corriente.
     * - Por cobrar (COLLECT): cada guía se cobra al entregar con su importe nuevo.
     *
     * @return array{modalidad: string, a_cobrar: float, saldo_a_favor: float, traspasado: float}
     */
    private function conciliar(Guia $g, ?Guia $n, float $antes, User $u, string $motivo): array
    {
        $r = ['modalidad' => $g->modalidad_pago, 'a_cobrar' => 0.0, 'saldo_a_favor' => 0.0, 'traspasado' => 0.0];
        $t1 = round((float) $g->importe_total, 2);
        $t2 = round((float) ($n?->importe_total ?? 0), 2);
        if ($g->modalidad_pago === 'CREDITO') {
            if (abs($t1 - $antes) >= 0.01) {
                CuentaCorrienteMov::create(['cliente_id' => $g->cliente_id, 'tipo' => 'AJUSTE', 'guia_id' => $g->id, 'importe' => round($t1 - $antes, 2),
                    'descripcion' => mb_substr("Ajuste por {$motivo}", 0, 200), 'fecha' => now(), 'created_by' => $u->id]);
            }
            if ($n && $t2 > 0) {
                CuentaCorrienteMov::create(['cliente_id' => $n->cliente_id, 'tipo' => 'CARGO', 'guia_id' => $n->id, 'importe' => $t2,
                    'vence_en' => now()->addDays((int) ($g->cliente?->dias_credito ?? 0))->toDateString(),
                    'descripcion' => "Guía {$n->numero} ({$motivo})", 'fecha' => now(), 'created_by' => $u->id]);
            }

            return $r;
        }
        if (! in_array($g->modalidad_pago, ['PREPAGO', 'COD'], true)) {
            return $r;
        }
        $pagos = Pago::where('guia_id', $g->id)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')->orderByDesc('id')->get();
        $pagado = round((float) $pagos->sum('importe'), 2);
        if ($pagado <= 0) {
            return $r;
        }
        $exceso = round($pagado - $t1, 2);
        // Lo pagado de más en la original pasa a la nueva partiendo los pagos (los últimos primero).
        $traspasar = $n ? min(max($exceso, 0), $t2) : 0.0;
        foreach ($pagos as $p) {
            if ($traspasar <= 0) {
                break;
            }
            $parte = min($traspasar, (float) $p->importe);
            if ($parte >= (float) $p->importe - 0.001) {
                $p->update(['guia_id' => $n->id, 'referencia_externa' => trim(($p->referencia_externa ?? '')." · traspaso del pago {$p->id} por {$motivo}", ' ·')]);
            } else {
                $p->update(['importe' => round((float) $p->importe - $parte, 2)]);
                $copia = $p->replicate(['importe', 'guia_id']);
                $copia->fill(['importe' => round($parte, 2), 'guia_id' => $n->id, 'referencia_externa' => trim(($p->referencia_externa ?? '')." · traspaso del pago {$p->id} por {$motivo}", ' ·')])->save();
            }
            $traspasar = round($traspasar - $parte, 2);
            $r['traspasado'] = round($r['traspasado'] + $parte, 2);
        }
        $sobra = round($pagado - $t1 - $t2, 2);
        if ($sobra > 0) {
            CuentaCorrienteMov::create(['cliente_id' => $g->cliente_id, 'tipo' => 'AJUSTE', 'guia_id' => $g->id, 'importe' => -$sobra,
                'descripcion' => mb_substr("Saldo a favor por {$motivo}", 0, 200), 'fecha' => now(), 'created_by' => $u->id]);
            $r['saldo_a_favor'] = $sobra;
        } else {
            $r['a_cobrar'] = abs($sobra);
        }

        return $r;
    }

    private function recalcular(Guia $g, bool $conSeguro = true): void
    {
        $c = $this->tarifas->resolve($g);
        $g->update(['importe_flete' => $c['flete'], 'importe_recargos' => $c['recargos'], 'importe_total' => round($c['flete'] + $c['recargos'] + ($conSeguro ? (float) $g->importe_seguro : 0), 2),
            'peso_real_kg' => round((float) $g->piezas->sum('peso_kg'), 2), 'peso_volumetrico_kg' => $c['peso_volumetrico_kg'], 'peso_tarifable_kg' => $c['peso_tarifable_kg']]);
        $g->cargos()->whereNotIn('concepto', ['SEGURO', 'ALMACENAJE'])->delete();
        if ($c['flete'] > 0) {
            $g->cargos()->create(['concepto' => 'FLETE', 'importe' => $c['flete']]);
        }
        foreach ($c['detalle_recargos'] as $rec) {
            $g->cargos()->create(['concepto' => $rec['concepto'], 'importe' => $rec['importe']]);
        }
    }

    /** Nros. de pieza y códigos de nuevo (1/N … N/N); el sticker anterior ya no vale. */
    private function renumerar(Guia $g): void
    {
        $sigla = tenant()?->siglaOperativa() ?? 'EMP';
        $piezas = Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->get();
        foreach ($piezas as $p) {
            DB::table('pieza')->where('id', $p->id)->update(['nro_pieza' => $p->nro_pieza + 1000, 'codigo' => mb_substr($p->codigo, 0, 26).'~'.$p->nro_pieza]);
        }
        foreach ($piezas->values() as $i => $p) {
            DB::table('pieza')->where('id', $p->id)->update(['nro_pieza' => $i + 1, 'codigo' => "{$sigla}-".str_pad((string) $g->numero, 8, '0', STR_PAD_LEFT).'-'.($i + 1).'/'.$piezas->count(),
                'etiqueta_impresa' => false, 'etiqueta_estado' => $p->etiqueta_estado === 'IMPRESA' ? 'PENDIENTE' : $p->etiqueta_estado]);
        }
    }

    private function exigirEnOrigen(Guia $g): void
    {
        in_array($g->estado, self::EN_ORIGEN, true)
            ?: throw ValidationException::withMessages(['guia' => "La guía {$g->numero} ya salió de origen (estado {$g->estado}): no se puede dividir ni reclasificar."]);
    }
}
