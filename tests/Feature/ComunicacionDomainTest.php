<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\EnlaceDestinatario;
use App\Models\Guia;
use App\Models\MensajeEntrante;
use App\Models\Notificacion;
use App\Models\PlantillaNotificacion;
use App\Models\SolicitudCambioEntrega;
use Illuminate\Database\QueryException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Fase 8 del plan de migración a STAGE-CARGO: comunicación y autogestión del
 * destinatario -- `plantilla_notificacion`+`notificacion`, `chat`+
 * `chat_mensaje`, `enlace_destinatario`, `solicitud_cambio_entrega`(con
 * `fn_valida_cambio_destinatario()` real), `mensaje_entrante`.
 */
class ComunicacionDomainTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearGuia(): array
    {
        $branch = Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);

        return [$cliente, $ciudad, $guia];
    }

    public function test_notificacion_se_asocia_a_su_plantilla_y_a_la_guia(): void
    {
        $tenant = $this->createTenant('test-comunicacion-notif');
        tenancy()->initialize($tenant);

        [, , $guia] = $this->crearGuia();
        $plantilla = PlantillaNotificacion::create(['evento' => 'guia.en_ruta', 'canal' => 'WHATSAPP', 'cuerpo' => 'Tu envío {{numero}} va en camino']);
        $notif = Notificacion::create(['guia_id' => $guia->id, 'plantilla_id' => $plantilla->id, 'canal' => 'WHATSAPP', 'destino' => '70000000']);

        $this->assertSame('PENDIENTE', $notif->estado);
        $this->assertSame($plantilla->id, $notif->plantilla->id);
    }

    public function test_enlace_destinatario_guarda_solo_el_hash_y_resuelve_por_el_token_en_claro(): void
    {
        $tenant = $this->createTenant('test-comunicacion-enlace');
        tenancy()->initialize($tenant);

        [, , $guia] = $this->crearGuia();
        [$enlace, $token] = EnlaceDestinatario::generarPara($guia, '70000000');

        $this->assertNotSame($token, $enlace->token_hash, 'El token en claro nunca debe guardarse tal cual.');
        $this->assertSame($enlace->id, EnlaceDestinatario::resolverToken($token)?->id);
        $this->assertNull(EnlaceDestinatario::resolverToken('token-invalido'));

        $enlace->update(['revocado' => true]);
        $this->assertNull(EnlaceDestinatario::resolverToken($token), 'Un enlace revocado no debe resolver aunque el token sea correcto.');
    }

    public function test_cambio_de_fecha_simple_se_aplica_directo(): void
    {
        $tenant = $this->createTenant('test-comunicacion-fecha');
        tenancy()->initialize($tenant);

        [, , $guia] = $this->crearGuia();

        $cambio = SolicitudCambioEntrega::create(['guia_id' => $guia->id, 'tipo' => 'FECHA', 'nueva_fecha' => now()->addDays(2)]);

        $this->assertSame('APLICADA', $cambio->estado);
    }

    public function test_cambio_de_lugar_por_whatsapp_exige_verificacion_otp(): void
    {
        $tenant = $this->createTenant('test-comunicacion-lugar');
        tenancy()->initialize($tenant);

        [$cliente, $ciudad, $guia] = $this->crearGuia();
        $direccion = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $ciudad->id, 'calle' => 'x', 'punto' => [-63.18, -17.78]]);

        $this->expectException(QueryException::class);
        SolicitudCambioEntrega::create(['guia_id' => $guia->id, 'tipo' => 'DIRECCION', 'nueva_direccion_id' => $direccion->id, 'verificado_otp' => false]);
    }

    public function test_cambio_de_lugar_asegurado_queda_pendiente_de_aprobacion(): void
    {
        $tenant = $this->createTenant('test-comunicacion-aprobacion');
        tenancy()->initialize($tenant);

        [$cliente, $ciudad, $guia] = $this->crearGuia();
        $guia->update(['asegurado' => true, 'valor_declarado' => 100]);
        $direccion = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $ciudad->id, 'calle' => 'x', 'punto' => [-63.18, -17.78]]);

        $cambio = SolicitudCambioEntrega::create(['guia_id' => $guia->id, 'tipo' => 'DIRECCION', 'nueva_direccion_id' => $direccion->id, 'verificado_otp' => true]);

        // Bug real encontrado con este mismo test: fn_valida_cambio_destinatario
        // reescribe NEW.estado en la BD, pero Eloquent no vuelve a leer la fila
        // después del INSERT -- sin refresh(), $cambio->estado se queda con el
        // default de PHP ('APLICADA'), no con lo que el trigger decidió de verdad.
        $this->assertSame('PENDIENTE_APROBACION', $cambio->refresh()->estado);
    }

    public function test_una_guia_ya_entregada_no_admite_mas_cambios(): void
    {
        $tenant = $this->createTenant('test-comunicacion-entregada');
        tenancy()->initialize($tenant);

        [, , $guia] = $this->crearGuia();
        $guia->update(['estado' => 'ENT']);

        $this->expectException(QueryException::class);
        SolicitudCambioEntrega::create(['guia_id' => $guia->id, 'tipo' => 'FECHA', 'nueva_fecha' => now()->addDay()]);
    }

    public function test_mensaje_entrante_se_asocia_a_la_guia_por_el_boton_que_apreto(): void
    {
        $tenant = $this->createTenant('test-comunicacion-mensaje');
        tenancy()->initialize($tenant);

        [, , $guia] = $this->crearGuia();
        $mensaje = MensajeEntrante::create(['celular' => '70000000', 'guia_id' => $guia->id, 'tipo' => 'BOTON', 'contenido' => 'CONFIRMAR']);

        $this->assertSame($guia->id, $mensaje->guia->id);
    }
}
