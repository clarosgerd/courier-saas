<?php

namespace App\Support\Pagos;

use App\Models\CobroQr;
use App\Support\Pagos\Sip\SipCliente;
use App\Support\Pagos\Sip\SipError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;

/**
 * Driver `sip`: cobros QR con SIP de MC4, en la cuenta de la empresa (`ConfigPasarelaQr`).
 *
 * - El `alias` del QR en SIP es el `codigo` del cobro (uuid): con eso llega el aviso de pago.
 * - El QR vence en SIP al final del día (SIP solo acepta fecha); los 10 minutos de la app se
 *   cumplen inhabilitándolo en SIP cuando vence o se reemplaza (`inhabilitar`).
 * - El aviso de pago llega a `POST /api/webhooks/qr/sip/{callback_token}` de la empresa
 *   (`SipQrWebhookController`); además, al consultar el estado se le pregunta a SIP (respaldo si
 *   el aviso no llega).
 */
class PasarelaQrSip implements PasarelaQr
{
    public function __construct(private SipCliente $sip, private string $callbackUrl) {}

    public function nombre(): string
    {
        return 'SIP';
    }

    public function generar(CobroQr $cobro): array
    {
        try {
            $qr = $this->sip->generarQr($cobro->codigo, $this->glosa($cobro), (float) $cobro->monto, $this->callbackUrl, now('America/La_Paz'));
        } catch (SipError|ConnectionException $e) {
            report($e);
            throw new QrNoDisponible('No pudimos generar el QR con el banco. Probá de nuevo en unos minutos.', 'QR_NO_DISPONIBLE', 503);
        }
        $imagen = (string) ($qr['imagenQr'] ?? '');

        return [
            'qr' => str_starts_with($imagen, 'data:') ? $imagen : "data:image/png;base64,{$imagen}",
            'referencia' => isset($qr['idQr']) ? (string) $qr['idQr'] : null,
        ];
    }

    public function consultar(CobroQr $cobro): ?string
    {
        try {
            $e = $this->sip->estado($cobro->codigo);
        } catch (SipError|ConnectionException $e) {
            report($e);

            return null; // el aviso de pago sigue llegando por el webhook
        }

        return ($e['estadoActual'] ?? null) === 'PAGADO' ? self::referenciaPago($e, $cobro->codigo) : null;
    }

    public function inhabilitar(CobroQr $cobro): void
    {
        try {
            $this->sip->inhabilitar($cobro->codigo);
        } catch (SipError|ConnectionException $e) {
            report($e);
        }
    }

    /** Referencia del pago para el `pago`: número de orden del banco, o el id del QR, o el alias. */
    public static function referenciaPago(array $datos, string $alias): string
    {
        return (string) ($datos['numeroOrdenOriginante'] ?? null ?: ($datos['idQr'] ?? null ?: $alias));
    }

    /** Glosa que ve el que paga en su banco (≤ 30 caracteres, sin tildes). */
    private function glosa(CobroQr $c): string
    {
        $numero = $c->guia?->numero;
        $texto = match ($c->concepto) {
            'GUIA' => "Envio {$numero}",
            'COD' => "Cobro envio {$numero}",
            'CAMBIO' => "Cambio entrega {$numero}",
            'SALDO' => 'Pago de saldo',
            'CARGA' => 'Envios carga masiva',
            default => 'Pago',
        };

        return Str::limit(Str::ascii(trim($texto)), 30, '');
    }
}
