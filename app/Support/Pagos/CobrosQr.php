<?php

namespace App\Support\Pagos;

use App\Actions\Facturacion\FacturarCobroAction;
use App\Jobs\EnviarFacturaErp;
use App\Models\CargaMasiva;
use App\Models\Cliente;
use App\Models\ClienteUsuario;
use App\Models\CobroQr;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\SolicitudCambioEntrega;
use App\Support\Calendario\Calendario;
use App\Support\Cli\CargaMasivaCliente;
use App\Support\Log\CambiosDestinatario;
use App\Support\Notificaciones\NotificadorGuia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * StageCLI · cobros por QR: emitir (vence a los 10 minutos), consultar el estado ("Esperando pago…"
 * → "Pago recibido") y confirmar. Al confirmar el de una guía se registra el `pago` (FLETE, QR) y
 * se factura, igual que un cobro del mostrador.
 *
 * Fechas como hora de pared (`Y-m-d H:i:s`), igual que el resto de la app.
 */
class CobrosQr
{
    public const VIGENCIA_MIN = 10;

    public function __construct(private FacturarCobroAction $facturacion = new FacturarCobroAction) {}

    /** El proveedor depende de la configuración de la empresa: se resuelve en cada uso. */
    private function pasarela(): PasarelaQr
    {
        return app(PasarelaQr::class);
    }

    /** Un QR nuevo; anula el que estuviera esperando para lo mismo. */
    public function emitir(Cliente $cliente, ?Guia $guia, string $concepto, float $monto, ?ClienteUsuario $autor = null, ?int $cargaId = null): CobroQr
    {
        return DB::transaction(function () use ($cliente, $guia, $concepto, $monto, $autor, $cargaId) {
            $this->anular(CobroQr::where('cliente_id', $cliente->id)->where('concepto', $concepto)
                ->when($guia, fn ($q) => $q->where('guia_id', $guia->id), fn ($q) => $q->whereNull('guia_id'))
                ->when($cargaId, fn ($q) => $q->where('carga_masiva_id', $cargaId)));

            $cobro = new CobroQr([
                'codigo' => (string) Str::uuid(), 'cliente_id' => $cliente->id, 'guia_id' => $guia?->id, 'concepto' => $concepto,
                'monto' => round($monto, 2), 'estado' => 'ESPERANDO', 'proveedor' => $this->pasarela()->nombre(), 'carga_masiva_id' => $cargaId,
                'vence_en' => now()->addMinutes(self::VIGENCIA_MIN)->format('Y-m-d H:i:s'), 'cliente_usuario_id' => $autor?->id,
                'qr' => '',
            ]);
            ['qr' => $cobro->qr, 'referencia' => $cobro->referencia_proveedor] = $this->pasarela()->generar($cobro);
            $cobro->save();

            return $cobro;
        });
    }

    /**
     * DST-07: QR del recargo de un cambio de lugar. Lo paga el destinatario (no es cliente): el QR queda
     * atado a la solicitud y, al pagarse, el cambio se aplica solo.
     */
    public function emitirCambio(SolicitudCambioEntrega $cambio): CobroQr
    {
        return DB::transaction(function () use ($cambio) {
            $this->anular(CobroQr::where('solicitud_cambio_id', $cambio->id));

            $cobro = new CobroQr([
                'codigo' => (string) Str::uuid(), 'cliente_id' => null, 'guia_id' => $cambio->guia_id, 'concepto' => 'CAMBIO',
                'solicitud_cambio_id' => $cambio->id, 'monto' => round((float) $cambio->recargo, 2), 'estado' => 'ESPERANDO',
                'proveedor' => $this->pasarela()->nombre(), 'vence_en' => now()->addMinutes(self::VIGENCIA_MIN)->format('Y-m-d H:i:s'), 'qr' => '',
            ]);
            ['qr' => $cobro->qr, 'referencia' => $cobro->referencia_proveedor] = $this->pasarela()->generar($cobro);
            $cobro->save();

            return $cobro;
        });
    }

    /** Como `emitir`, pero si el QR no se pudo generar devuelve null (lo que lo acompaña ya se creó). */
    public function emitirSiSePuede(Cliente $cliente, ?Guia $guia, string $concepto, float $monto, ?ClienteUsuario $autor = null): ?CobroQr
    {
        try {
            return $this->emitir($cliente, $guia, $concepto, $monto, $autor);
        } catch (QrNoDisponible) {
            return null;
        }
    }

    /** Estado al día: pregunta al proveedor si sigue esperando y lo vence si pasaron los 10 minutos. */
    public function actualizar(CobroQr $cobro): CobroQr
    {
        if ($cobro->estado !== 'ESPERANDO') {
            return $cobro;
        }
        if ($referencia = $this->pasarela()->consultar($cobro)) {
            return $this->confirmar($cobro, $referencia);
        }
        if (substr((string) $cobro->getRawOriginal('vence_en'), 0, 19) <= now()->format('Y-m-d H:i:s')) {
            $cobro->update(['estado' => 'VENCIDO']);
            $this->pasarela()->inhabilitar($cobro);
        }

        return $cobro;
    }

    /**
     * Anula los QR que seguían esperando (de la consulta dada) y los inhabilita en el proveedor
     * después del commit, para que nadie pague uno reemplazado.
     *
     * @param  Builder<CobroQr>  $consulta
     */
    public function anular($consulta): void
    {
        $cobros = $consulta->where('estado', 'ESPERANDO')->lockForUpdate()->get();
        if ($cobros->isEmpty()) {
            return;
        }
        CobroQr::whereKey($cobros->modelKeys())->update(['estado' => 'ANULADO']);
        DB::afterCommit(fn () => $cobros->each(fn (CobroQr $c) => $this->pasarela()->inhabilitar($c)));
    }

    /** El banco avisó que se pagó: registra el pago (y la factura, si es de una guía). */
    public function confirmar(CobroQr $cobro, string $referencia): CobroQr
    {
        return DB::transaction(function () use ($cobro, $referencia) {
            $cobro = CobroQr::lockForUpdate()->findOrFail($cobro->id);
            if ($cobro->estado === 'PAGADO') {
                return $cobro;
            }
            // StageCLI · carga masiva: un QR por todas sus guías → un pago por guía y una sola factura agrupada.
            if ($cobro->concepto === 'CARGA') {
                return $this->confirmarCarga($cobro, $referencia);
            }
            if ($cobro->concepto === 'CAMBIO') {
                return $this->confirmarCambio($cobro, $referencia);
            }
            $guia = $cobro->guia;
            // StageMESSENGER: el cobrado en la entrega (envío por cobrar o contra entrega) entra a la jornada del mensajero.
            $jornada = $cobro->jornada_id ? DB::table('jornada')->where('id', $cobro->jornada_id)->first(['id', 'sucursal_id']) : null;
            $pago = Pago::create([
                'cliente_id' => $cobro->cliente_id, 'guia_id' => $guia?->id,
                'concepto' => match ($cobro->concepto) {
                    'GUIA' => 'FLETE', 'COD' => 'COD', default => 'ABONO_CC'
                },
                'medio' => 'QR', 'importe' => $cobro->monto, 'estado' => 'CONFIRMADO',
                'referencia_externa' => $referencia, 'sucursal_id' => $jornada?->sucursal_id ?? $guia?->sucursal_origen_id, 'pagado_en' => now(),
                'cobrado_por' => $cobro->cobrado_por, 'jornada_id' => $jornada?->id,
            ]);
            $cobro->update(['estado' => 'PAGADO', 'pagado_en' => now()->format('Y-m-d H:i:s'), 'pago_id' => $pago->id, 'referencia_proveedor' => $referencia]);

            // Pago del saldo de la cuenta corriente: el abono (como uno registrado en StageADMIN).
            if ($cobro->concepto === 'SALDO') {
                CuentaCorrienteMov::create([
                    'cliente_id' => $cobro->cliente_id, 'tipo' => 'ABONO', 'pago_id' => $pago->id, 'importe' => -abs((float) $cobro->monto),
                    'descripcion' => "Pago QR {$referencia}", 'fecha' => now(),
                ]);
            }

            // El contra entrega es valor de la mercadería (del remitente): no se factura.
            if ($guia && $cobro->concepto !== 'COD') {
                $cliente = $cobro->cliente;
                $this->facturacion->facturar($guia, (float) $cobro->monto, $guia->factura_datos, [
                    'cliente_id' => $cliente->id,
                    'nit_ci' => $cliente->tipo_persona === 'CORPORATIVO' ? $cliente->nit : ($cliente->nit ?: $cliente->nro_documento),
                    'razon_social' => $cliente->razon_social ?: $cliente->nombre,
                ], null, $guia->sucursal_origen_id, 'QR');
            }

            return $cobro->fresh();
        });
    }

    /**
     * DST-07: recargo pagado → pago (CAMBIO_ENTREGA, QR) y factura a nombre del destinatario; la solicitud pasa a
     * APLICADA (si seguía esperando el pago) y se lleva a la guía.
     */
    private function confirmarCambio(CobroQr $cobro, string $referencia): CobroQr
    {
        $guia = $cobro->guia;
        $pago = Pago::create([
            'cliente_id' => null, 'guia_id' => $guia->id, 'concepto' => 'CAMBIO_ENTREGA', 'medio' => 'QR', 'importe' => $cobro->monto,
            'estado' => 'CONFIRMADO', 'referencia_externa' => $referencia, 'sucursal_id' => $guia->sucursal_destino_id, 'pagado_en' => now(),
        ]);
        $cobro->update(['estado' => 'PAGADO', 'pagado_en' => now()->format('Y-m-d H:i:s'), 'pago_id' => $pago->id, 'referencia_proveedor' => $referencia]);

        $cambio = SolicitudCambioEntrega::lockForUpdate()->findOrFail($cobro->solicitud_cambio_id);
        $cambio->update(['pago_id' => $pago->id]);
        if ($cambio->estado === 'PENDIENTE_PAGO') {
            $cambio->update(['estado' => 'APLICADA', 'resuelto_en' => now()->format('Y-m-d H:i:s')]);
            app(CambiosDestinatario::class)->aplicar($cambio->fresh());
            DB::afterCommit(fn () => (new NotificadorGuia)->notificar($guia->fresh(), 'CAMBIO_CONFIRMADO'));
        }

        $d = $guia->destinatario ?? [];
        $this->facturacion->facturar($guia, (float) $cobro->monto, null, [
            'nit_ci' => $d['documento'] ?? null, 'razon_social' => $d['nombre'] ?? null,
        ], null, $guia->sucursal_destino_id, 'QR', ['CAMBIO_ENTREGA' => (float) $cobro->monto]);

        return $cobro->fresh();
    }

    private function confirmarCarga(CobroQr $cobro, string $referencia): CobroQr
    {
        $carga = CargaMasiva::findOrFail($cobro->carga_masiva_id);
        $guias = app(CargaMasivaCliente::class)->guiasQrPendientes($carga);
        $primero = null;
        foreach ($guias as $g) {
            // `referencia_externa` es única por medio: la lleva solo el primer pago.
            $pago = Pago::create([
                'cliente_id' => $cobro->cliente_id, 'guia_id' => $g->id, 'concepto' => 'FLETE', 'medio' => 'QR', 'importe' => $g->importe_total,
                'estado' => 'CONFIRMADO', 'referencia_externa' => $primero ? null : $referencia, 'sucursal_id' => $g->sucursal_origen_id, 'pagado_en' => now(),
            ]);
            $primero ??= $pago;
        }
        $cobro->update(['estado' => 'PAGADO', 'pagado_en' => now()->format('Y-m-d H:i:s'), 'pago_id' => $primero?->id, 'referencia_proveedor' => $referencia]);
        if ($guias->isNotEmpty()) {
            $cliente = $cobro->cliente;
            $datos = $carga->confirmacion['factura'] ?? [];
            $factura = Factura::create([
                'cliente_id' => $cliente->id, 'sucursal_id' => $guias->first()->sucursal_origen_id, 'tipo' => 'AGRUPADA',
                'importe_total' => round((float) $guias->sum('importe_total'), 2),
                'nit_ci' => ($datos['nit_ci'] ?? null) ?: (($cliente->tipo_persona === 'CORPORATIVO' ? $cliente->nit : ($cliente->nit ?: $cliente->nro_documento)) ?: '0'),
                'razon_social' => ($datos['razon_social'] ?? null) ?: ($cliente->razon_social ?: $cliente->nombre), 'estado' => 'PENDIENTE',
                'medio_pago' => 'QR',
            ]);
            foreach ($guias as $g) {
                $factura->guias()->attach($g->id, ['importe' => $g->importe_total]);
                $factura->agregarLinea('FLETE', (float) $g->importe_total, $g);
            }
            EnviarFacturaErp::dispatch($factura->id)->afterCommit();
        }

        return $cobro->fresh();
    }

    /** @return array{codigo: string, estado: string, monto: float, qr: string|null, vence_en: string, segundos_restantes: int, pagado_en: string|null} */
    public static function json(CobroQr $c): array
    {
        $vence = substr((string) $c->getRawOriginal('vence_en'), 0, 19);

        return [
            'codigo' => $c->codigo,
            /** ESPERANDO ("Esperando pago…"), PAGADO, VENCIDO ("El QR venció. Generar otro") o ANULADO. */
            'estado' => $c->estado,
            'monto' => (float) $c->monto,
            /** Lo que se dibuja: el texto del QR, o la imagen `data:image/png;base64,…` que da el banco (SIP). */
            'qr' => $c->estado === 'ESPERANDO' ? $c->qr : null,
            'vence_en' => $vence,
            /** Para la cuenta regresiva. */
            'segundos_restantes' => $c->estado === 'ESPERANDO' ? max(0, strtotime($vence) - strtotime(now()->format('Y-m-d H:i:s'))) : 0,
            'pagado_en' => Calendario::localONull($c->getRawOriginal('pagado_en'), 'Y-m-d H:i:s'),
        ];
    }
}
