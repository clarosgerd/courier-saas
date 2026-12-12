<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Models\PlantillaNotificacion;
use App\Support\WhatsApp\EnvioWhatsApp;
use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** ADM-15: `notificaciones:dia-entrega` avisa a los destinatarios de las guías de hoy, una sola vez. */
class DiaEntregaNotificacionTest extends StageAdminTestCase
{
    /** @var list<array{celular: string, plantilla: string, parametros: list<string>}> */
    public array $enviados = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $this->app->instance(WhatsAppSender::class, new class($test) implements WhatsAppSender
        {
            public function __construct(private DiaEntregaNotificacionTest $test) {}

            public function enviarPlantilla(string $celular, string $plantilla, array $parametros = []): EnvioWhatsApp
            {
                $this->test->enviados[] = compact('celular', 'plantilla', 'parametros');

                return new EnvioWhatsApp(ok: true, id: 'wamid.'.count($this->test->enviados));
            }

            public function enviarCodigo(string $celular, string $plantilla, string $codigo): EnvioWhatsApp
            {
                return $this->enviarPlantilla($celular, $plantilla, [$codigo]);
            }
        });
    }

    public function test_avisa_las_entregas_de_hoy_con_su_ventana_y_no_repite(): void
    {
        $this->aMediodiaEnBolivia();
        $this->empresa('test-sa-dia-entrega');
        $mensajero = $this->usuario('moto@sa-dia.test', 'mensajero');

        $this->tenant->run(function () use ($mensajero) {
            PlantillaNotificacion::create(['evento' => 'DIA_ENTREGA', 'canal' => 'WHATSAPP', 'plantilla_ext' => 'dia_entrega',
                'cuerpo' => 'Hola {nombre}, hoy entregamos tu envío {guia} entre {ventana}.', 'estado_meta' => 'APROBADA']);
            $guia = fn (string $nombre, string $tel) => (new CreateGuiaAction)->handle([
                'sender_name' => 'R', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => $nombre, 'recipient_phone' => $tel,
                'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            ]);

            // 1) En una ruta de hoy, con ventana en la tarea.
            $enRuta = $guia('Ana', '71111111');
            $ruta = DB::table('ruta')->insertGetId(['user_id' => $mensajero, 'fecha' => now()->toDateString(), 'estado' => 'PLANIFICADA']);
            DB::table('tarea')->insert(['tipo' => 'ENTREGA', 'guia_id' => $enRuta->id, 'ruta_id' => $ruta, 'user_id' => $mensajero,
                'punto' => DB::raw("ST_GeogFromText('POINT(-63.18 -17.78)')"), 'estado' => 'ASIGNADA',
                'ventana_desde' => now()->setTime(9, 0), 'ventana_hasta' => now()->setTime(12, 0)]);

            // 2) Sin ruta, con su ventana de entrega hoy.
            $conVentana = $guia('Beto', '72222222');
            DB::table('guia')->where('id', $conVentana->id)->update(['ventana_desde' => now()->setTime(14, 0), 'ventana_hasta' => now()->setTime(18, 0)]);

            // 3) Mañana: no.  4) Ya entregada: no.
            $manana = $guia('Caro', '73333333');
            DB::table('guia')->where('id', $manana->id)->update(['ventana_desde' => now()->addDay()->setTime(9, 0), 'ventana_hasta' => now()->addDay()->setTime(12, 0)]);
            $entregada = $guia('Dani', '74444444');
            DB::table('guia')->where('id', $entregada->id)->update(['estado' => 'ENT', 'ventana_desde' => now()->setTime(9, 0), 'ventana_hasta' => now()->setTime(10, 0)]);

            Artisan::call('notificaciones:dia-entrega');
            Artisan::call('notificaciones:dia-entrega'); // la segunda vez no repite
        });
        tenancy()->end();

        $this->assertCount(2, $this->enviados);
        $porCelular = collect($this->enviados)->keyBy('celular');
        $this->assertSame(['Ana', '09:00–12:00'], [$porCelular['71111111']['parametros'][0], $porCelular['71111111']['parametros'][2]]);
        $this->assertSame('14:00–18:00', $porCelular['72222222']['parametros'][2]);
        $this->assertSame('dia_entrega', $porCelular['72222222']['plantilla']);
    }
}
