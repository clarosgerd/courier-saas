<?php

namespace App\Support\Integraciones;

use App\Models\Parametro;
use App\Models\User;
use App\Support\Facturacion\Erpbo\ConfigErpbo;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\EstadoSin;
use App\Support\Pagos\ConfigPasarelaQr;
use App\Support\Pagos\Sip\SipCliente;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * StageADMIN · ADM-02 pestaña Integraciones: estado de ERPbo, QR, WhatsApp y mapas, con "Probar
 * conexión". Cada prueba hace lo más real que hoy se puede hacer con lo que hay integrado y nunca
 * expone credenciales. Estados: OK (verde), ERROR (rojo), SIMULADO (amarillo: funciona sin el
 * proveedor real) y NO_CONFIGURADA (gris). La última prueba queda guardada en `parametro`
 * (`integracion.{codigo}`), con quién y cuándo.
 */
class ProbadorIntegraciones
{
    public const INTEGRACIONES = [
        'facturacion' => 'Facturación electrónica (ERPbo)',
        'qr' => 'Cobro con QR',
        'whatsapp' => 'WhatsApp (Meta Cloud API)',
        'mapas' => 'Mapas y geografía (PostGIS)',
    ];

    /** @return list<array<string, mixed>> estado de cada integración (configuración + última prueba) */
    public function estados(): array
    {
        $ultimas = Parametro::where('clave', 'like', 'integracion.%')->pluck('valor', 'clave');

        return collect(self::INTEGRACIONES)->map(fn ($nombre, $codigo) => [
            'codigo' => $codigo, 'nombre' => $nombre,
            'configurada' => $this->configurada($codigo),
            'ultima_prueba' => $ultimas["integracion.{$codigo}"] ?? null,
        ])->values()->all();
    }

    /** @return array{codigo: string, nombre: string, estado: string, detalle: string, latencia_ms: int, probado_en: string, probado_por: ?string} */
    public function probar(string $codigo, ?User $user = null): array
    {
        $inicio = hrtime(true);
        try {
            [$estado, $detalle] = match ($codigo) {
                'facturacion' => $this->facturacion(),
                'qr' => $this->qr(),
                'whatsapp' => $this->whatsapp(),
                'mapas' => $this->mapas(),
            };
        } catch (\Throwable $e) {
            [$estado, $detalle] = ['ERROR', 'No se pudo conectar: '.mb_substr($e->getMessage(), 0, 300)];
        }

        $resultado = [
            'codigo' => $codigo, 'nombre' => self::INTEGRACIONES[$codigo], 'estado' => $estado, 'detalle' => $detalle,
            'latencia_ms' => (int) round((hrtime(true) - $inicio) / 1e6),
            'probado_en' => now()->toIso8601String(), 'probado_por' => $user?->name,
        ];
        Parametro::updateOrCreate(['clave' => "integracion.{$codigo}"], ['valor' => $resultado]);

        return $resultado;
    }

    private function configurada(string $codigo): bool
    {
        return match ($codigo) {
            'facturacion' => config('services.facturacion.driver') === 'erpbo' ? ConfigErpbo::de(tenant()) !== null : true,
            'qr' => config('services.qr.driver') === 'sip' ? ConfigPasarelaQr::de(tenant()) !== null : true,
            'whatsapp' => config('services.whatsapp.driver') === 'meta' && filled(config('services.whatsapp.meta.token')),
            'mapas' => true,
        };
    }

    /** @return array{0: string, 1: string} */
    private function facturacion(): array
    {
        if (config('services.facturacion.driver') !== 'erpbo') {
            return ['SIMULADO', 'Facturas simuladas (números SIM-…): sirven para operar y probar, pero no tienen validez ante el SIN.'];
        }
        $cliente = ErpboCliente::deEmpresa();
        if (! $cliente) {
            return ['NO_CONFIGURADA', 'Faltan las credenciales de ERPbo de la empresa: sin ellas no se emite ninguna factura.'];
        }
        // Token nuevo (prueba NIT, usuario, contraseña e IMEI/MAC) y una consulta real: las
        // sucursales que la empresa tiene registradas en el SIN, más el estado del SIN.
        $cliente->token(renovar: true);
        $sucursales = $cliente->catalogo('sucursales', fresco: true);
        $sin = app(EstadoSin::class)->consultar($cliente);
        $lista = collect($sucursales)->map(fn ($s) => "{$s['codigo']} ({$s['descripcion']})")->implode(', ');

        return [
            $sin['en_linea'] ? 'OK' : 'ERROR',
            sprintf('ERPbo aceptó las credenciales del NIT %s. Sucursales en el SIN: %s. Estado del SIN: %s%s',
                $cliente->nit(), $lista ?: 'ninguna', $sin['mensaje'],
                $sin['en_linea'] ? '' : ' Las facturas quedan en cola; si se entregan facturas manuales, registralas como contingencia (CAFC).'),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function qr(): array
    {
        if (config('services.qr.driver') !== 'sip') {
            return ['SIMULADO', 'Cobros QR simulados: los QR no cobran de verdad (en desarrollo se marcan pagados a mano).'];
        }
        $c = ConfigPasarelaQr::de(tenant());
        if (($c['proveedor'] ?? null) !== 'SIP') {
            return ['NO_CONFIGURADA', 'Faltan las credenciales de SIP (MC4) de la empresa: sin ellas no se emiten QR.'];
        }
        // Pedir un token nuevo prueba usuario, contraseña y API key sin generar ningún QR.
        (new SipCliente(Arr::only($c, ['username', 'password', 'apikey', 'apikey_servicio']), (string) tenant()->getTenantKey()))->token(renovar: true);

        return ['OK', "SIP (MC4) aceptó las credenciales del usuario {$c['username']}."];
    }

    /** Consulta real a Meta: datos del número de la plataforma (nombre verificado y calidad). @return array{0: string, 1: string} */
    private function whatsapp(): array
    {
        $c = config('services.whatsapp.meta');
        if (config('services.whatsapp.driver') !== 'meta' || blank($c['token'] ?? null) || blank($c['phone_number_id'] ?? null)) {
            return ['NO_CONFIGURADA', 'WhatsApp en modo "log": los mensajes no salen (falta configurar Meta Cloud API en la plataforma).'];
        }

        $r = Http::withToken($c['token'])->timeout(10)
            ->get("{$c['base_url']}/{$c['api_version']}/{$c['phone_number_id']}", ['fields' => 'display_phone_number,verified_name,quality_rating']);
        if ($r->failed()) {
            return ['ERROR', 'Meta respondió '.$r->status().': '.($r->json('error.message') ?? 'sin detalle').'.'];
        }
        $webhook = filled($c['app_secret'] ?? null) ? 'webhook de estados configurado' : 'webhook de estados SIN configurar (no se sabrá si llegan o se leen)';

        return ['OK', sprintf('Número %s (%s), calidad %s; %s.', $r->json('display_phone_number') ?? '?', $r->json('verified_name') ?? 'sin nombre verificado', $r->json('quality_rating') ?? 'sin dato', $webhook)];
    }

    /** @return array{0: string, 1: string} */
    private function mapas(): array
    {
        $version = DB::selectOne('select postgis_lib_version() as v')->v;
        $zonas = DB::table('zona_reparto')->where('activa', true)->count();
        $distancia = DB::selectOne("select round((ST_Distance('SRID=4326;POINT(-63.18 -17.78)'::geography, 'SRID=4326;POINT(-68.15 -16.50)'::geography) / 1000)::numeric) as km")->km;

        return ['OK', "PostGIS {$version} responde (Santa Cruz–La Paz: {$distancia} km en línea recta); {$zonas} zona(s) de reparto activa(s). El mapa base y el ruteo por calles los resuelve cada app."];
    }
}
