<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Pagos\ConfigPasarelaQr;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-02 Integraciones → Cobro con QR: las credenciales de la empresa en su proveedor
 * QR (hoy SIP de MC4). Se cobran en la cuenta de la empresa. Los secretos se guardan encriptados y
 * nunca se devuelven: solo si están cargados. Para cambiar uno se manda de nuevo; si no viene, se
 * conserva el que estaba.
 */
#[Group('ADM-02 Empresa y parámetros', weight: 2)]
class PasarelaQrController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->datos(ConfigPasarelaQr::de(tenant()))]);
    }

    #[BodyParameter('proveedor', 'Hoy solo SIP (MC4).', type: 'string', example: 'SIP')]
    #[BodyParameter('username', 'Usuario de SIP.', type: 'string', example: 'courier_demo')]
    #[BodyParameter('password', 'Contraseña de SIP. Obligatoria la primera vez; si no viene se conserva.', type: 'string', required: false)]
    #[BodyParameter('apikey', 'API key de autenticación (para pedir el token). Obligatoria la primera vez.', type: 'string', required: false)]
    #[BodyParameter('apikey_servicio', 'API key del servicio (para generar y consultar QR). Obligatoria la primera vez.', type: 'string', required: false)]
    #[BodyParameter('callback_usuario', 'Usuario del Basic Auth que SIP manda al avisar un pago (el configurado en MC4). Opcional.', type: 'string', required: false)]
    #[BodyParameter('callback_password', 'Contraseña de ese Basic Auth.', type: 'string', required: false)]
    public function update(Request $request): JsonResponse
    {
        $actual = ConfigPasarelaQr::de(tenant());
        $nuevo = ! $actual || ($request->input('proveedor') !== ($actual['proveedor'] ?? null));
        $secreto = fn () => [$nuevo ? 'required' : 'nullable', 'string', 'max:500'];
        $d = $request->validate([
            'proveedor' => ['required', Rule::in(array_keys(ConfigPasarelaQr::PROVEEDORES))],
            'username' => ['required', 'string', 'max:100'],
            'password' => $secreto(),
            'apikey' => $secreto(),
            'apikey_servicio' => $secreto(),
            'callback_usuario' => ['nullable', 'string', 'max:100'],
            'callback_password' => [Rule::requiredIf(fn () => filled($request->input('callback_usuario')) && blank($actual['callback_password'] ?? null)), 'nullable', 'string', 'max:200'],
        ]);
        if ($nuevo) {
            ConfigPasarelaQr::quitar(tenant());
        }
        $datos = ConfigPasarelaQr::guardar(tenant(), $d);
        if (! $request->filled('callback_usuario') && $request->exists('callback_usuario')) {
            unset($datos['callback_usuario'], $datos['callback_password']);
            tenant()->qr_gateway_config = json_encode($datos);
            tenant()->save();
        }

        return response()->json(['data' => $this->datos($datos)]);
    }

    public function destroy(): JsonResponse
    {
        ConfigPasarelaQr::quitar(tenant());

        return response()->json(['data' => $this->datos(null)]);
    }

    private function datos(?array $c): array
    {
        return [
            ...ConfigPasarelaQr::publico($c),
            /** `simulado` (QR de prueba, desarrollo) o `sip` (cobros reales). */
            'driver' => config('services.qr.driver'),
            /** Dirección del aviso de pago (se manda sola en cada QR; sirve para revisarla con MC4). */
            'callback_url' => $c ? route('tenant.webhooks.qr.sip', ['token' => $c['callback_token']]) : null,
        ];
    }
}
