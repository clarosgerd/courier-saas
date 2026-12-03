<?php

namespace App\Support\Mensajero;

use App\Actions\CreateGuiaAction;
use App\Models\Dispositivo;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\RangoNumeracion;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Tarifas\TarifaResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-12 Recojo con validación y MSG-13 Recojo sin pre-guía.
 *
 * Por cada pre-guía del recojo: se leen sus piezas y se registran peso y medidas reales. Si cambia el
 * importe ("Antes Bs 45,00 → Ahora Bs 60,00") hace falta la aceptación del cliente (firma o "El
 * cliente acepta"): sin ella responde 409 `REQUIERE_ACEPTACION` y no guarda nada. Asegurado: al
 * completar, mínimo 2 fotos (contenido y embalaje cerrado) y el número de precinto. Contado al recojo
 * (paga al mensajero): se cobra antes de completar. "Recojo completado": las guías recogidas pasan a
 * REC; las que el cliente no entregó vuelven a borrador.
 */
class RecojosMensajero
{
    public function __construct(private EntregasMensajero $entregas, private TarifaResolver $tarifas) {}

    /** Lo que se cobra en el recojo: el flete de una guía al contado que todavía no se pagó. */
    public function porCobrar(Guia $g): array
    {
        if ($g->modalidad_pago !== 'PREPAGO' || in_array($g->medio_pago_previsto, ['SUCURSAL', 'CREDITO'], true)) {
            return [];
        }
        $pagado = (float) DB::table('pago')->where('guia_id', $g->id)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')->sum('importe');
        $m = round((float) $g->importe_total - $pagado, 2);

        return $m > 0 ? [['concepto' => 'FLETE', 'nombre' => 'Envío al contado', 'importe' => $m]] : [];
    }

    /**
     * Peso y medidas reales de las piezas de una guía (todas leídas).
     *
     * @param  list<array{codigo: string, peso_kg: float, largo_cm?: ?float, ancho_cm?: ?float, alto_cm?: ?float}>  $piezas
     * @return array{antes: float, ahora: float, cambio: bool, peso_tarifable_kg: float}
     */
    public function medir(Tarea $t, Guia $g, array $piezas, bool $aceptado, ?UploadedFile $firma): array
    {
        $this->exigirDelRecojo($t, $g);
        $mias = Pieza::where('guia_id', $g->id)->get()->keyBy('codigo');
        $leidas = collect($piezas)->keyBy('codigo');
        if ($faltan = $mias->keys()->diff($leidas->keys())->values()->all()) {
            throw ValidationException::withMessages(['piezas' => 'Faltan leer: '.implode(', ', $faltan).'.']);
        }
        if ($ajenas = $leidas->keys()->diff($mias->keys())->values()->all()) {
            throw ValidationException::withMessages(['piezas' => 'No son de esta guía: '.implode(', ', $ajenas).'.']);
        }
        $antes = round((float) $g->importe_total, 2);

        return DB::transaction(function () use ($g, $mias, $leidas, $aceptado, $firma, $antes) {
            foreach ($leidas as $codigo => $p) {
                $mias[$codigo]->update(['peso_kg' => $p['peso_kg'], 'largo_cm' => $p['largo_cm'] ?? null, 'ancho_cm' => $p['ancho_cm'] ?? null, 'alto_cm' => $p['alto_cm'] ?? null]);
            }
            $calculo = $this->tarifas->resolve($g->fresh(['piezas', 'cliente', 'servicio', 'sucursalOrigen']));
            $ahora = round($calculo['flete'] + $calculo['recargos'] + (float) $g->importe_seguro, 2);
            $cambio = abs($ahora - $antes) >= 0.01;
            if ($cambio && ! $aceptado) {
                // Al abortar, la transacción deshace las medidas: no queda nada guardado.
                abort(response()->json(['message' => 'Cambió el importe: "Antes Bs '.number_format($antes, 2, ',', '.').' → Ahora Bs '.number_format($ahora, 2, ',', '.').'". Pedí la aceptación del cliente.',
                    'codigo' => 'REQUIERE_ACEPTACION', 'antes' => $antes, 'ahora' => $ahora, 'peso_tarifable_kg' => (float) $calculo['peso_tarifable_kg']], 409));
            }
            $g->update([
                'importe_flete' => $calculo['flete'], 'importe_recargos' => $calculo['recargos'], 'importe_total' => $ahora,
                'peso_real_kg' => round($leidas->sum('peso_kg'), 2),
                'peso_volumetrico_kg' => $calculo['peso_volumetrico_kg'], 'peso_tarifable_kg' => $calculo['peso_tarifable_kg'],
            ]);
            if ($cambio) {
                $g->cargos()->where('concepto', '<>', 'SEGURO')->delete();
                if ($calculo['flete'] > 0) {
                    $g->cargos()->create(['concepto' => 'FLETE', 'importe' => $calculo['flete']]);
                }
                foreach ($calculo['detalle_recargos'] as $r) {
                    $g->cargos()->create(['concepto' => $r['concepto'], 'importe' => $r['importe']]);
                }
                activity()->performedOn($g)->withProperties(['antes' => $antes, 'ahora' => $ahora, 'firma' => $firma?->store("recojos/{$g->id}", 'local')])
                    ->log('Re-peso en el recojo aceptado por el cliente');
            }

            return ['antes' => $antes, 'ahora' => $ahora, 'cambio' => $cambio, 'peso_tarifable_kg' => (float) $calculo['peso_tarifable_kg']];
        });
    }

    /** MSG-10 en el recojo: cobrar el envío al contado. */
    public function cobrar(Tarea $t, Guia $g, User $u, string $medio, ?float $recibido, ?string $cupon = null): array
    {
        $this->exigirDelRecojo($t, $g);
        $item = $this->porCobrar($g)[0] ?? throw ValidationException::withMessages(['guia' => 'Esta guía no tiene nada para cobrar en el recojo.']);

        return $this->entregas->cobrarItem($g, $u, $item, $medio, $recibido, $cupon);
    }

    /**
     * "Recojo completado". `$guiaIds`: las que el cliente entregó; `$seguro`: [guia_id => ['fotos' => [...], 'precinto' => '...']].
     */
    public function completar(Tarea $t, User $u, array $guiaIds, array $seguro, ?array $punto, ?string $ocurridoEn): void
    {
        $this->exigirActiva($t);
        $s = $t->solicitud;
        $guias = $s->guias()->get()->keyBy('id');
        if (! $guiaIds || array_diff($guiaIds, $guias->keys()->all())) {
            throw ValidationException::withMessages(['guias' => 'Indicá las guías que recogiste (de este recojo).']);
        }
        foreach ($guiaIds as $id) {
            $g = $guias[$id];
            if (Pieza::where('guia_id', $g->id)->whereNull('peso_kg')->exists()) {
                throw ValidationException::withMessages(['guias' => "Falta pesar las piezas de la guía {$g->numero}."]);
            }
            if ($g->asegurado && (count($seguro[$id]['fotos'] ?? []) < 2 || empty($seguro[$id]['precinto']))) {
                throw ValidationException::withMessages(['seguro' => "La guía {$g->numero} es asegurada: mínimo 2 fotos (contenido y embalaje cerrado) y el número de precinto."]);
            }
            if ($pend = $this->porCobrar($g->fresh())) {
                abort(response()->json(['message' => "Falta cobrar la guía {$g->numero}: Bs ".number_format($pend[0]['importe'], 2).'.', 'codigo' => 'COBRO_PENDIENTE', 'guia' => $g->numero], 422));
            }
        }
        $jornada = $this->entregas->jornada($u);
        $cuando = $this->entregas->cuando($ocurridoEn);

        DB::transaction(function () use ($t, $u, $s, $guias, $guiaIds, $seguro, $punto, $jornada, $cuando) {
            foreach ($guias as $id => $g) {
                if (in_array($id, $guiaIds, true)) {
                    $evidencia = isset($seguro[$id]) ? ['fotos_seguro' => array_map(fn (UploadedFile $f) => $f->store("recojos/{$g->id}", 'local'), $seguro[$id]['fotos']),
                        'precinto' => $seguro[$id]['precinto']] : null;
                    foreach (Pieza::where('guia_id', $g->id)->get() as $p) {
                        $g->eventos()->create(['pieza_id' => $p->id, 'estado' => 'REC', 'ocurrido_en' => $cuando, 'user_id' => $u->id, 'sucursal_id' => $jornada->sucursal_id,
                            'punto' => $punto, 'referencia' => $evidencia, 'descripcion' => "Recogido por {$u->name}"]);
                    }
                    $this->entregas->sincronizar($g->fresh());
                } else {
                    // No la entregó: vuelve a borrador (pre-guía sin recojo).
                    foreach (Pieza::where('guia_id', $g->id)->pluck('id') as $piezaId) {
                        $g->eventos()->create(['pieza_id' => $piezaId, 'estado' => 'PRE', 'ocurrido_en' => $cuando, 'user_id' => $u->id, 'descripcion' => 'El cliente no la entregó en el recojo']);
                    }
                    $g->update(['estado' => 'PRE']);
                    DB::table('solicitud_recojo_guia')->where('solicitud_id', $s->id)->where('guia_id', $id)->delete();
                }
            }
            $s->update(['estado' => 'RECOGIDA']);
            $t->update(['estado' => 'COMPLETADA', 'atendida_en' => $cuando, 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
        });
    }

    /** Recojo fallido (cliente ausente, cerrado...): con motivo y foto; el cliente lo reprograma desde StageCLI. */
    public function fallido(Tarea $t, User $u, string $motivo, UploadedFile $foto, ?string $ocurridoEn): void
    {
        $this->exigirActiva($t);
        $cuando = $this->entregas->cuando($ocurridoEn);
        DB::transaction(function () use ($t, $motivo, $foto, $cuando) {
            $foto->store("recojos/fallidos/{$t->id}", 'local');
            $t->solicitud->update(['estado' => 'FALLIDA']);
            $t->update(['estado' => 'FALLIDA', 'observaciones' => mb_substr($motivo, 0, 300), 'atendida_en' => $cuando, 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
        });
    }

    /**
     * MSG-13: guía nueva en el recojo (el cliente no la cargó), del cliente del recojo y numerada con el
     * rango del celular si trae `numero`.
     */
    public function nuevaGuia(Tarea $t, User $u, array $d, ?string $dispositivoHeader): Guia
    {
        $this->exigirActiva($t);
        $s = $t->solicitud;
        $c = $s->cliente;
        $dispositivo = $dispositivoHeader ? Dispositivo::where('identificador', $dispositivoHeader)->where('user_id', $u->id)->where('estado', 'ACTIVO')->first() : null;
        if (! empty($d['numero'])) {
            if (! $dispositivo) {
                throw ValidationException::withMessages(['numero' => 'Solo el celular aprobado del mensajero trae su propio número de guía.']);
            }
            RangoNumeracion::usarNumeroDeDispositivo($dispositivo->id, (int) $d['numero']);
        }
        $origen = DB::table('direccion')->join('ciudad', 'ciudad.id', '=', 'direccion.ciudad_id')->where('direccion.id', $s->direccion_id)
            ->first(['ciudad.nombre as ciudad', 'direccion.calle', 'direccion.numero']);

        return DB::transaction(function () use ($s, $c, $d, $dispositivo, $origen) {
            $g = app(CreateGuiaAction::class)->handle([
                'canal' => $dispositivo ? 'APP' : 'MOSTRADOR', 'recogida' => true, 'numero' => $d['numero'] ?? null,
                'cliente_id' => $c->id, 'branch_id' => $s->sucursal_id, 'servicio_id' => $d['servicio_id'] ?? null,
                'sender_name' => $c->nombre, 'sender_phone' => $c->celular ?? '-', 'sender_address' => trim(($origen->calle ?? '').' '.($origen->numero ?? '')),
                'recipient_name' => $d['destinatario_nombre'], 'recipient_phone' => $d['destinatario_celular'], 'recipient_address' => $d['direccion'] ?? '-',
                'origin_city' => $origen->ciudad ?? null, 'destination_city' => $d['ciudad_destino'],
                'piezas' => $d['piezas'], 'modalidad_pago' => $d['modalidad_pago'],
                'cod_amount' => $d['monto_cod'] ?? 0, 'direccion_recojo_id' => null,
            ]);
            DB::table('solicitud_recojo_guia')->insert(['solicitud_id' => $s->id, 'guia_id' => $g->id]);

            return $g;
        });
    }

    public function exigirDelRecojo(Tarea $t, Guia $g): void
    {
        $this->exigirActiva($t);
        if (! DB::table('solicitud_recojo_guia')->where('solicitud_id', $t->solicitud_id)->where('guia_id', $g->id)->exists()) {
            throw ValidationException::withMessages(['guia' => 'Esa guía no es de este recojo.']);
        }
    }

    private function exigirActiva(Tarea $t): void
    {
        if ($t->tipo !== 'RECOJO' || ! in_array($t->estado, TareasMensajero::ACTIVA, true)) {
            throw ValidationException::withMessages(['tarea' => 'Este recojo ya no está pendiente.']);
        }
    }
}
