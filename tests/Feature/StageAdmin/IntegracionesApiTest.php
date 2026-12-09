<?php

namespace Tests\Feature\StageAdmin;

use Illuminate\Support\Facades\Http;

/** ADM-02 pestaña Integraciones: estado y "Probar conexión" de ERPbo, QR, WhatsApp y mapas. */
class IntegracionesApiTest extends StageAdminTestCase
{
    public function test_probar_conexion_de_cada_integracion(): void
    {
        $this->empresa('test-sa-integraciones');
        $this->usuario('admin@sa-int.test');
        $this->usuario('caja@sa-int.test', 'cajero');
        $admin = $this->token('admin@sa-int.test');
        $i = "{$this->base}/admin/empresa/integraciones";
        config(['services.whatsapp.driver' => 'log', 'services.facturacion.driver' => 'simulado', 'services.qr.driver' => 'simulado']);

        $this->como($admin)->getJson($i)->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.codigo', 'facturacion')->assertJsonPath('data.0.ultima_prueba', null)
            ->assertJsonPath('data.1.configurada', true)  // qr simulado
            ->assertJsonPath('data.2.configurada', false); // whatsapp en modo log

        // Sin proveedor real: simulado / no configurada (gris o amarillo, nunca un falso verde).
        $this->como($admin)->postJson("{$i}/facturacion/probar")->assertOk()->assertJsonPath('data.estado', 'SIMULADO');
        $this->como($admin)->postJson("{$i}/qr/probar")->assertOk()->assertJsonPath('data.estado', 'SIMULADO');
        $this->como($admin)->postJson("{$i}/whatsapp/probar")->assertOk()->assertJsonPath('data.estado', 'NO_CONFIGURADA');
        $this->como($admin)->postJson("{$i}/mapas/probar")->assertOk()->assertJsonPath('data.estado', 'OK')
            ->assertJsonPath('data.detalle', fn ($d) => str_contains($d, 'PostGIS') && str_contains($d, 'km en línea recta'));

        // WhatsApp con Meta: consulta real al número (fallida y correcta).
        config([
            'services.whatsapp.driver' => 'meta', 'services.whatsapp.meta.token' => 'tok', 'services.whatsapp.meta.phone_number_id' => '999',
            'services.whatsapp.meta.app_secret' => null,
        ]);
        Http::fake(['graph.facebook.com/v21.0/999*' => Http::sequence()
            ->push(['error' => ['message' => 'Invalid OAuth access token.']], 401)
            ->push(['display_phone_number' => '+591 70000000', 'verified_name' => 'Courier Andino', 'quality_rating' => 'GREEN'], 200)]);
        $this->como($admin)->postJson("{$i}/whatsapp/probar")->assertOk()
            ->assertJsonPath('data.estado', 'ERROR')->assertJsonPath('data.detalle', 'Meta respondió 401: Invalid OAuth access token..');
        $this->como($admin)->postJson("{$i}/whatsapp/probar")->assertOk()
            ->assertJsonPath('data.estado', 'OK')
            ->assertJsonPath('data.detalle', 'Número +591 70000000 (Courier Andino), calidad GREEN; webhook de estados SIN configurar (no se sabrá si llegan o se leen).')
            ->assertJsonPath('data.probado_por', 'Admin');
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer tok') && str_contains($r->url(), 'fields=display_phone_number'));

        // ERPbo elegido pero sin credenciales de la empresa.
        config(['services.facturacion.driver' => 'erpbo']);
        $this->como($admin)->postJson("{$i}/facturacion/probar")->assertOk()->assertJsonPath('data.estado', 'NO_CONFIGURADA');

        // La última prueba queda guardada; desconocida → 404; sin permiso → 403.
        $this->como($admin)->getJson($i)->assertOk()
            ->assertJsonPath('data.2.ultima_prueba.estado', 'OK')->assertJsonPath('data.2.configurada', true)
            ->assertJsonPath('data.3.ultima_prueba.estado', 'OK');
        $this->como($admin)->postJson("{$i}/ftp/probar")->assertNotFound();
        $this->como($this->token('caja@sa-int.test'))->postJson("{$i}/mapas/probar")->assertForbidden();
    }
}
