<?php

namespace App\Support\Pagos;

use App\Actions\Facturacion\FacturarCobroAction;
use App\Models\Cliente;
use App\Models\ClienteUsuario;
use App\Models\CobroQr;
use App\Models\CuentaCorrienteMov;
use App\Models\Guia;
use App\Models\Pago;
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

    public function __construct(
        private PasarelaQr $pasarela,
        private FacturarCobroAction $facturacion = new FacturarCobroAction,
    ) {}

    /** Un QR nuevo; anula el que estuviera esperando para lo mismo. */
    public function emitir(Cliente $cliente, ?Guia $guia, string $concepto, float $monto, ?ClienteUsuario $autor = null): CobroQr
    {
        return DB::transaction(function () use ($cliente, $guia, $concepto, $monto, $autor) {
            CobroQr::where('cliente_id', $cliente->id)->where('concepto', $concepto)->where('estado', 'ESPERANDO')
                ->when($guia, fn ($q) => $q->where('guia_id', $guia->id), fn ($q) => $q->whereNull('guia_id'))
                ->update(['estado' => 'ANULADO']);

            $cobro = new CobroQr([
                'codigo' => (string) Str::uuid(), 'cliente_id' => $cliente->id, 'guia_id' => $guia?->id, 'concepto' => $concepto,
                'monto' => round($monto, 2), 'estado' => 'ESPERANDO', 'proveedor' => $this->pasarela->nombre(),
                'vence_en' => now()->addMinutes(self::VIGENCIA_MIN)->format('Y-m-d H:i:s'), 'cliente_usuario_id' => $autor?->id,
                'qr' => '',
            ]);
            ['qr' => $cobro->qr, 'referencia' => $cobro->referencia_proveedor] = $this->pasarela->generar($cobro);
            $cobro->save();

            return $cobro;
        });
    }

    /** Estado al día: pregunta al proveedor si sigue esperando y lo vence si pasaron los 10 minutos. */
    public function actualizar(CobroQr $cobro): CobroQr
    {
        if ($cobro->estado !== 'ESPERANDO') {
            return $cobro;
        }
        if ($referencia = $this->pasarela->consultar($cobro)) {
            return $this->confirmar($cobro, $referencia);
        }
        if (substr((string) $cobro->getRawOriginal('vence_en'), 0, 19) <= now()->format('Y-m-d H:i:s')) {
            $cobro->update(['estado' => 'VENCIDO']);
        }

        return $cobro;
    }

    /** El banco avisó que se pagó: registra el pago (y la factura, si es de una guía). */
    public function confirmar(CobroQr $cobro, string $referencia): CobroQr
    {
        return DB::transaction(function () use ($cobro, $referencia) {
            $cobro = CobroQr::lockForUpdate()->findOrFail($cobro->id);
            if ($cobro->estado === 'PAGADO') {
                return $cobro;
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
                ], null, $guia->sucursal_origen_id);
            }

            return $cobro->fresh();
        });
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
            'qr' => $c->estado === 'ESPERANDO' ? $c->qr : null,
            'vence_en' => $vence,
            /** Para la cuenta regresiva. */
            'segundos_restantes' => $c->estado === 'ESPERANDO' ? max(0, strtotime($vence) - strtotime(now()->format('Y-m-d H:i:s'))) : 0,
            'pagado_en' => $c->pagado_en ? substr((string) $c->getRawOriginal('pagado_en'), 0, 19) : null,
        ];
    }
}
