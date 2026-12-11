<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Facturacion\ColaFacturas;
use App\Support\Facturacion\Erpbo\ConfigErpbo;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-02 Integraciones → Facturación electrónica: las credenciales de la empresa en
 * ERPbo (cada courier factura con su NIT). La contraseña se guarda encriptada y nunca se devuelve:
 * solo si está cargada. Para cambiarla se manda de nuevo; si no viene, se conserva.
 */
#[Group('ADM-02 Empresa y parámetros', weight: 2)]
class FacturacionErpboController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->datos(ConfigErpbo::de(tenant()))]);
    }

    #[BodyParameter('nit', 'NIT de la empresa (el emisor de las facturas).', type: 'string', example: '1020304050')]
    #[BodyParameter('usuario', 'Usuario de la empresa en ERPbo.', type: 'string', example: 'courier.demo')]
    #[BodyParameter('password', 'Contraseña de ERPbo. Obligatoria la primera vez o si cambia el NIT; si no viene se conserva.', type: 'string', required: false)]
    #[BodyParameter('imeimac', 'IMEI o MAC del equipo registrado en ERPbo para facturar (la plataforma usa uno solo).', type: 'string', example: '56:3C:43:56:C7:B8')]
    #[BodyParameter('usuario_factura', 'Nombre que va en el campo "usuario" de cada factura. Opcional: por defecto, el usuario de ERPbo.', type: 'string', required: false)]
    public function update(Request $request): JsonResponse
    {
        $actual = ConfigErpbo::de(tenant());
        $nuevo = ! $actual || (string) $request->input('nit') !== (string) ($actual['nit'] ?? '');
        $d = $request->validate([
            'nit' => ['required', 'regex:/^\d{5,20}$/'],
            'usuario' => ['required', 'string', 'max:100'],
            'password' => [Rule::requiredIf($nuevo), 'nullable', 'string', 'max:200'],
            'imeimac' => ['required', 'string', 'max:60'],
            'usuario_factura' => ['nullable', 'string', 'max:60'],
        ], ['nit.regex' => 'El NIT son solo números (5 a 20 dígitos).']);
        if ($nuevo) {
            ConfigErpbo::quitar(tenant());
        }

        $config = ConfigErpbo::guardar(tenant(), $d);
        app(ColaFacturas::class)->reencolarConfiguracion();

        return response()->json(['data' => $this->datos($config)]);
    }

    public function destroy(): JsonResponse
    {
        ConfigErpbo::quitar(tenant());

        return response()->json(['data' => $this->datos(null)]);
    }

    private function datos(?array $c): array
    {
        return [
            ...ConfigErpbo::publico($c),
            /** `simulado` (facturas de prueba SIM-…, sin validez) o `erpbo` (facturas reales). */
            'driver' => config('services.facturacion.driver'),
            /** A qué ERPbo se conecta la plataforma (pruebas o producción). */
            'url' => config('services.erpbo.url'),
        ];
    }
}
