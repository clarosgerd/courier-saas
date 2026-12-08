<?php

namespace App\Http\Controllers;

use App\Models\CobroQr;
use App\Support\Pagos\CobrosQr;
use App\Support\Pagos\ConfigPasarelaQr;
use App\Support\Pagos\PasarelaQrSip;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Aviso de pago de SIP (MC4): cuando alguien paga un QR, SIP llama al `callback` que se mandó al
 * generarlo (`/api/webhooks/qr/sip/{token}` de la empresa). El token de la URL identifica y valida
 * a la empresa; si la empresa cargó el usuario y la contraseña del aviso (los que configuró en MC4),
 * además se exige ese Basic Auth.
 *
 * SIP espera `{"codigo":"0000","mensaje":"Registro Exitoso"}`; cualquier otro código lo toma como
 * error (`9999`) y reintenta.
 */
class SipQrWebhookController extends Controller
{
    public function __invoke(Request $request, CobrosQr $cobros, string $token): JsonResponse
    {
        $config = ConfigPasarelaQr::de(tenant());
        if (($config['proveedor'] ?? null) !== 'SIP' || ! hash_equals((string) ($config['callback_token'] ?? ''), $token)) {
            return $this->error('No autorizado', 401);
        }
        if (filled($config['callback_usuario'] ?? null)) {
            $ok = hash_equals((string) $config['callback_usuario'], (string) $request->getUser())
                && hash_equals((string) ($config['callback_password'] ?? ''), (string) $request->getPassword());
            if (! $ok) {
                return $this->error('No autorizado', 401);
            }
        }

        $alias = (string) $request->input('alias', '');
        $cobro = Str::isUuid($alias) ? CobroQr::where('codigo', $alias)->first() : null;
        if (! $cobro) {
            Log::warning('SIP: aviso de pago de un QR desconocido', ['alias' => $alias, 'idQr' => $request->input('idQr')]);

            return $this->error('QR desconocido', 404);
        }
        if (abs((float) $request->input('monto', $cobro->monto) - (float) $cobro->monto) >= 0.01) {
            Log::warning('SIP: el monto pagado no coincide con el del QR', ['alias' => $alias, 'monto' => $request->input('monto'), 'esperado' => $cobro->monto]);
        }
        // Se pagó aunque para la app ya estuviera vencido o reemplazado: la plata entró, se registra.
        if ($cobro->estado !== 'ESPERANDO' && $cobro->estado !== 'PAGADO') {
            Log::warning("SIP: pago de un QR {$cobro->estado}", ['alias' => $alias]);
        }

        $cobros->confirmar($cobro, PasarelaQrSip::referenciaPago($request->all(), $alias));

        return response()->json(['codigo' => '0000', 'mensaje' => 'Registro Exitoso']);
    }

    private function error(string $mensaje, int $status): JsonResponse
    {
        return response()->json(['codigo' => '9999', 'mensaje' => $mensaje], $status);
    }
}
