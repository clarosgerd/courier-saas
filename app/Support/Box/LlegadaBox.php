<?php

namespace App\Support\Box;

use App\Actions\Mostrador\EntregarEnVentanillaAction;
use App\Models\BoxEmbarque;
use App\Models\BoxPaquete;
use App\Models\Branch;
use App\Models\Excepcion;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\User;
use App\Support\Log\AlmacenLog;
use App\Support\Notificaciones\NotificadorGuia;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageBOX · BOX-04 Llegada, cobro y entrega.
 *
 * Llegada a la sucursal de destino del embarque (liberado de aduana): recepción teórica ("Recibir
 * todo") o física, paquete por paquete leyendo el sticker, con faltantes al cerrar (como LOG-10).
 * Los paquetes de casilleros de esta sucursal quedan LISTOS para retirar (ALD) y el cliente recibe
 * el aviso con el monto; los de otra ciudad quedan EN_CAMINO (siguen por la red o por BOX-05).
 *
 * Entrega en oficina: buscar por casillero, carnet, tracking o código; el importe en Bs se calcula
 * con el tipo de cambio de venta del día; cobro en efectivo (Bs o USD) o QR y entrega con CI y firma
 * (la ventanilla de ADM-21, que factura). Entrega a domicilio en la misma ciudad: la guía pasa a
 * reparto como cualquier otra (LOG-04) y el mensajero cobra al entregar.
 */
class LlegadaBox
{
    public function __construct(private Embarques $embarques, private AlmacenLog $almacen, private NotificadorGuia $notificador,
        private EntregarEnVentanillaAction $ventanilla) {}

    // ── Llegada ──────────────────────────────────────────────────────────────────────────────────

    /** Embarques liberados o recibidos en la sucursal con la recepción abierta. */
    public function lista(int $sucursalId): array
    {
        return BoxEmbarque::where('sucursal_destino_id', $sucursalId)->whereIn('estado', ['LIBERADO', 'RECIBIDO'])->whereNull('recepcion_cerrada_en')
            ->orderBy('id')->get()->map(fn (BoxEmbarque $e) => $this->embarques->json($e) + ['recepcion' => $this->totales($e)])->values()->all();
    }

    public function detalle(BoxEmbarque $e): array
    {
        $paquetes = BoxPaquete::with(['casillero.cliente:id,nombre', 'guia:id,sucursal_destino_id'])->where('embarque_id', $e->id)->orderBy('codigo')->get();

        return $this->embarques->json($e) + ['recepcion' => $this->totales($e), 'cerrada' => $e->recepcion_cerrada_en !== null,
            'paquetes_recepcion' => $paquetes->map(fn (BoxPaquete $p) => ['id' => $p->id, 'codigo' => $p->codigo, 'casillero' => $p->casillero?->codigo,
                'cliente' => $p->casillero?->cliente?->nombre, 'recibido' => $p->recibido_bolivia_en !== null, 'estado' => $p->estado,
                /** Se queda en esta sucursal (listo para retirar) o sigue a otra ciudad. */
                'se_queda' => (int) $p->guia?->sucursal_destino_id === (int) $e->sucursal_destino_id])->values()];
    }

    /** "Recibir todo" (recepción teórica): llegó todo lo que se embarcó. */
    public function recibirTodo(BoxEmbarque $e, User $u): array
    {
        $e = $this->abrirRecepcion($e, $u);
        foreach (BoxPaquete::where('embarque_id', $e->id)->whereNull('recibido_bolivia_en')->get() as $p) {
            $this->recibir($e, $p, $u);
        }
        $e->update(['recepcion_cerrada_en' => now()->format('Y-m-d H:i:s'), 'recepcion_cerrada_por' => $u->id]);

        return $this->detalle($e->refresh());
    }

    /** Recepción física: leer el sticker de cada paquete. */
    public function leer(BoxEmbarque $e, string $codigo, User $u): array
    {
        $e = $this->abrirRecepcion($e, $u);
        $p = BoxPaquete::whereRaw('upper(codigo) = upper(?)', [trim($codigo)])->first() ?? throw ValidationException::withMessages(['codigo' => 'Código desconocido.']);
        if ($p->embarque_id !== $e->id) {
            throw ValidationException::withMessages(['codigo' => "{$p->codigo} no vino en el embarque {$e->codigo}."]);
        }
        if ($p->recibido_bolivia_en) {
            return ['resultado' => 'DUPLICADA', 'paquete' => $p->codigo, 'totales' => $this->totales($e)];
        }
        $this->recibir($e, $p, $u);

        return ['resultado' => 'OK', 'paquete' => $p->codigo, 'estado' => $p->refresh()->estado, 'totales' => $this->totales($e)];
    }

    /** Cerrar la recepción física: lo no leído queda faltante (una excepción por paquete). */
    public function cerrar(BoxEmbarque $e, User $u): array
    {
        if ($e->recepcion_cerrada_en || $e->estado !== 'RECIBIDO') {
            throw ValidationException::withMessages(['embarque' => 'La recepción no está abierta.']);
        }
        $faltantes = BoxPaquete::with('guia')->where('embarque_id', $e->id)->whereNull('recibido_bolivia_en')->get();
        DB::transaction(function () use ($e, $faltantes, $u) {
            foreach ($faltantes as $p) {
                Excepcion::create(['tipo' => 'FALTANTE_MANIFIESTO', 'severidad' => 'ALTA', 'guia_id' => $p->guia_id, 'pieza_id' => Pieza::where('guia_id', $p->guia_id)->value('id'),
                    'sucursal_id' => $e->sucursal_destino_id, 'detalle' => "Paquete {$p->codigo} no llegó en el embarque {$e->codigo}.", 'estado' => 'ABIERTA', 'detectada_en' => now()]);
            }
            $e->update(['recepcion_cerrada_en' => now()->format('Y-m-d H:i:s'), 'recepcion_cerrada_por' => $u->id]);
        });

        return $this->detalle($e->refresh()) + ['faltantes' => $faltantes->pluck('codigo')->values()];
    }

    // ── Entrega ──────────────────────────────────────────────────────────────────────────────────

    /** Paquetes listos para retirar en la sucursal, o la búsqueda por casillero, carnet, tracking o código. */
    public function buscar(int $sucursalId, string $q): array
    {
        $q = trim($q);

        return BoxPaquete::with(['casillero.cliente', 'guia'])->whereHas('guia', fn ($g) => $g->where('sucursal_destino_id', $sucursalId))
            ->when($q === '', fn ($w) => $w->where('estado', 'LISTO'))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereRaw('upper(codigo) = upper(?)', [$q])->orWhereRaw('upper(tracking) = upper(?)', [$q])
                ->orWhereHas('casillero', fn ($c) => $c->whereRaw('upper(codigo) = upper(?)', [$q])->orWhereHas('cliente', fn ($cl) => $cl->where('nro_documento', $q)->orWhere('nit', $q)))))
            ->orderBy('codigo')->limit(100)->get()->map(fn (BoxPaquete $p) => $this->entregaJson($p))->values()->all();
    }

    public function entregaJson(BoxPaquete $p): array
    {
        $tc = CotizadorBox::tipoCambio();

        return RecepcionBox::json($p) + [
            'sucursal_retiro' => $p->guia ? Branch::whereKey($p->guia->sucursal_destino_id)->value('name') : null,
            /** Importe a cobrar hoy: USD × tipo de cambio de venta del día. */
            'tipo_cambio_hoy' => $tc, 'importe_bs_hoy' => $tc ? round((float) $p->importe_usd * $tc, 2) : null,
            'pagado' => $p->guia_id && DB::table('pago')->where('guia_id', $p->guia_id)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')->exists(),
            'fotos' => array_keys($p->fotos ?? []),
        ];
    }

    /** Entregar en la oficina: cobro (efectivo Bs o USD, o QR), factura y CI, foto y firma de quien retira. */
    public function entregar(BoxPaquete $p, array $d, User $u): array
    {
        if ($p->estado !== 'LISTO') {
            throw ValidationException::withMessages(['paquete' => "El paquete {$p->codigo} no está listo para retirar ({$p->estado})."]);
        }
        $g = $this->actualizarImporte($p);
        $tc = CotizadorBox::exigirTipoCambio();
        $cobro = $d['cobro'] ?? null;
        if ($cobro && ($cobro['moneda'] ?? 'BOB') === 'USD' && isset($cobro['recibido'])) {
            // Efectivo en dólares: se convierte con la venta del día; el pago y la factura quedan en Bs.
            $cobro['referencia'] = trim(($cobro['referencia'] ?? '').' USD '.number_format((float) $cobro['recibido'], 2, '.', ''));
            $cobro['recibido'] = round((float) $cobro['recibido'] * $tc, 2);
        }
        $r = $this->ventanilla->entregar($g->load('piezas'), ['cobro' => $cobro, 'piezas' => [$p->codigo]] + $d, Branch::findOrFail($g->sucursal_destino_id), $u);
        $p->update(['estado' => 'ENTREGADO', 'entregado_en' => now()->format('Y-m-d H:i:s')]);

        return ['paquete' => $p->codigo, 'estado' => 'ENTREGADO', 'tipo_cambio' => $tc,
            'pagos' => collect($r['pagos'])->map(fn ($x) => ['concepto' => $x->concepto, 'medio' => $x->medio, 'importe' => (float) $x->importe])->values(),
            'cambio' => $r['cambio']];
    }

    /** Entrega a domicilio en la misma ciudad: la guía pasa a reparto y el mensajero cobra al entregar. */
    public function aDomicilio(BoxPaquete $p, array $d): array
    {
        if ($p->estado !== 'LISTO') {
            throw ValidationException::withMessages(['paquete' => "El paquete {$p->codigo} no está listo ({$p->estado})."]);
        }
        $g = $this->actualizarImporte($p);
        $g->update(['sucursal_retiro_id' => null, 'destinatario' => array_filter([...$g->destinatario, 'direccion' => $d['direccion'], 'referencia' => $d['referencia'] ?? null,
            'telefono' => $d['celular'] ?? ($g->destinatario['telefono'] ?? null)], fn ($v) => $v !== null),
            'punto_entrega' => sprintf('SRID=4326;POINT(%F %F)', (float) $d['lng'], (float) $d['lat'])]);
        $p->update(['estado' => 'EN_REPARTO']);

        return $this->entregaJson($p->refresh());
    }

    // ── Internos ─────────────────────────────────────────────────────────────────────────────────

    /** La recepción arranca con el embarque liberado (pasa a RECIBIDO) y sigue mientras no se cierre. */
    private function abrirRecepcion(BoxEmbarque $e, User $u): BoxEmbarque
    {
        if ($e->recepcion_cerrada_en) {
            throw ValidationException::withMessages(['embarque' => 'La recepción del embarque ya se cerró.']);
        }
        if ($e->estado === 'LIBERADO') {
            $e = $this->embarques->avanzar($e, $u);
        }
        if ($e->estado !== 'RECIBIDO') {
            throw ValidationException::withMessages(['embarque' => "El embarque {$e->codigo} todavía no está liberado de aduana ({$e->estado})."]);
        }

        return $e;
    }

    private function recibir(BoxEmbarque $e, BoxPaquete $p, User $u): void
    {
        $g = Guia::findOrFail($p->guia_id);
        $pieza = Pieza::with('guia')->where('guia_id', $g->id)->firstOrFail();
        $aqui = (int) $g->sucursal_destino_id === (int) $e->sucursal_destino_id;
        $sucursal = Branch::findOrFail($e->sucursal_destino_id);
        DB::transaction(function () use ($p, $pieza, $aqui, $sucursal, $g, $u) {
            $this->almacen->registrar($u, $sucursal->id, 'LLEGADA', $p->codigo, 'OK', null, $pieza, null, "Embarque BOX {$p->embarque_id}");
            $this->almacen->evento($pieza, $aqui ? 'ALD' : 'HUB', $sucursal->id, $u, $aqui ? "Listo para retirar en {$sucursal->name}"
                : 'En camino a '.Branch::whereKey($g->sucursal_destino_id)->value('name'));
            $p->update(['estado' => $aqui ? 'LISTO' : 'EN_CAMINO', 'recibido_bolivia_en' => now()->format('Y-m-d H:i:s'), 'recibido_bolivia_por' => $u->id]);
        });
        if ($aqui) {
            $tc = CotizadorBox::tipoCambio();
            $monto = 'USD '.number_format((float) $p->importe_usd, 2, ',', '.').($tc ? ' · Bs '.number_format(round((float) $p->importe_usd * $tc, 2), 2, ',', '.') : '');
            $this->notificador->notificar($g->fresh(), 'BOX_LISTO', ['detalle' => "{$monto} en {$sucursal->name}"]);
        }
    }

    /** El importe en Bs de la guía con el tipo de cambio de venta de hoy (lo cobran la ventanilla o el mensajero). */
    private function actualizarImporte(BoxPaquete $p): Guia
    {
        $g = Guia::findOrFail($p->guia_id);
        $tc = CotizadorBox::exigirTipoCambio();
        $bs = round((float) $p->importe_usd * $tc, 2);
        $g->update(['importe_flete' => $bs, 'importe_total' => $bs]);

        return $g->refresh();
    }

    private function totales(BoxEmbarque $e): array
    {
        $esperados = BoxPaquete::where('embarque_id', $e->id)->count();
        $recibidos = BoxPaquete::where('embarque_id', $e->id)->whereNotNull('recibido_bolivia_en')->count();

        return ['esperados' => $esperados, 'recibidos' => $recibidos, 'faltan' => $esperados - $recibidos];
    }
}
