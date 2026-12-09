<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Models\Servicio;
use App\Models\Tarifario;
use Illuminate\Support\Facades\DB;

/** StageADMIN · ADM-01 Tablero gerencial: KPIs y gráficos con datos controlados. */
class TableroApiTest extends StageAdminTestCase
{
    public function test_kpis_y_graficos_del_tablero(): void
    {
        $this->empresa('test-sa-tablero');
        $this->usuario('admin@sa-tab.test');
        $this->usuario('caja@sa-tab.test', 'cajero');

        $cliente = $this->tenant->run(function () {
            $servicio = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express 24h', 'ambito' => 'NACIONAL', 'horas_compromiso' => 24,
                'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 2]);
            $guia = function (float $importe, $creada, ?string $estado = null, $entregada = null, int $intentos = 0) use ($servicio) {
                $g = (new CreateGuiaAction)->handle([
                    'servicio_id' => $servicio->id, 'sender_name' => 'Tienda', 'sender_phone' => '70000001', 'sender_address' => 'x',
                    'recipient_name' => 'D', 'recipient_phone' => '7', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
                ]);
                DB::table('guia')->where('id', $g->id)->update(array_filter([
                    'importe_total' => $importe, 'created_at' => $creada, 'estado' => $estado, 'entregada_en' => $entregada, 'intentos_entrega' => $intentos,
                ], fn ($v) => $v !== null));

                return $g;
            };

            $hace3 = now()->subDays(3)->setTime(9, 0);
            $g1 = $guia(100, $hace3, 'ENT', $hace3->copy()->addHours(10));          // a tiempo, primer intento
            $g2 = $guia(50, $hace3, 'ENT', $hace3->copy()->addHours(30), 1);         // tarde, con un intento fallido
            $guia(70, now()->setTime(8, 0));                                         // en curso
            $guia(999, now()->subDays(2), 'ANU');                                    // anulada: no cuenta
            $guia(40, now()->subDays(10));                                           // período anterior

            DB::table('reclamo')->insert(['numero' => 1, 'guia_id' => $g2->id, 'cliente_id' => $g2->cliente_id, 'tipo' => 'DANO',
                'descripcion' => 'Caja golpeada', 'estado' => 'RECIBIDO', 'plazo_respuesta' => now()->addDays(5)->toDateString()]);
            DB::table('calificacion')->insert([
                ['guia_id' => $g1->id, 'estrellas' => 4, 'origen' => 'DESTINATARIO', 'created_at' => now()->subDays(2)],
                ['guia_id' => $g1->id, 'estrellas' => 5, 'origen' => 'REMITENTE', 'created_at' => now()->subDays(2)],
            ]);
            // Ventanilla (DOMICILIO exige una tarea de ruta; para el tablero da igual el modo).
            DB::table('intento_entrega')->insert(['modo' => 'VENTANILLA', 'sucursal_id' => $g2->sucursal_destino_id, 'receptor_doc' => '123',
                'guia_id' => $g2->id, 'resultado' => 'FALLIDO',
                'motivo_id' => DB::table('motivo_no_entrega')->where('codigo', 'AUS')->value('id'), 'ocurrido_en' => $hace3->copy()->addHours(20)]);

            return $g1->cliente_id;
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-tab.test');
        $url = "{$this->base}/admin/tablero?desde=".now()->subDays(6)->toDateString().'&hasta='.now()->toDateString();

        $r = $this->como($admin)->getJson($url)->assertOk()
            ->assertJsonPath('data.periodo.dias', 7)
            ->assertJsonPath('data.kpis.envios.valor', 3)
            ->assertJsonPath('data.kpis.envios.anterior', 1)
            ->assertJsonPath('data.kpis.envios.variacion_pct', 200)
            ->assertJsonPath('data.kpis.ventas.valor', 220)
            ->assertJsonPath('data.kpis.ventas.variacion_pct', 450)
            ->assertJsonPath('data.kpis.entrega_a_tiempo_pct.valor', 50)
            ->assertJsonPath('data.kpis.entrega_primer_intento_pct.valor', 50)
            ->assertJsonPath('data.kpis.dano_perdida_pct.valor', 33.3)
            ->assertJsonPath('data.kpis.reclamos_abiertos.valor', 1)
            ->assertJsonPath('data.kpis.costo_por_parada.valor', null)
            ->assertJsonPath('data.kpis.calificacion_promedio.valor', 4.5)
            ->assertJsonCount(7, 'data.graficos.envios_por_dia')
            ->assertJsonPath('data.graficos.envios_por_dia.3.envios', 2)
            ->assertJsonPath('data.graficos.envios_por_dia.6.envios', 1)
            ->assertJsonPath('data.graficos.a_tiempo_por_sucursal.0.a_tiempo_pct', 50)
            ->assertJsonPath('data.graficos.motivos_fallidos.0.motivo', 'Destinatario ausente')
            ->assertJsonPath('data.graficos.top_clientes.0.cliente_id', $cliente)
            ->assertJsonPath('data.graficos.top_clientes.0.ventas', 220)
            ->assertJsonPath('data.graficos.cambios_destinatario', []);

        // Filtro por otro cliente: nada.
        $this->como($admin)->getJson($url.'&cliente_id=999999')->assertOk()
            ->assertJsonPath('data.kpis.envios.valor', 0)->assertJsonPath('data.kpis.entrega_a_tiempo_pct.valor', null);
        // Sin fechas: últimos 30 días.
        $this->como($admin)->getJson("{$this->base}/admin/tablero")->assertOk()->assertJsonPath('data.periodo.dias', 30);

        // Estado de la empresa y si el cotizador puede dar precios (servicio visible + tarifario vigente).
        $this->tenant->run(fn () => Tarifario::query()->update(['activo' => false]));
        tenancy()->end();
        $this->como($admin)->getJson($url)->assertOk()
            ->assertJsonPath('data.empresa.estado', 'trial')
            ->assertJsonPath('data.empresa.cotizador.servicios_visibles', 1)
            ->assertJsonPath('data.empresa.cotizador.tarifarios_vigentes', 0)
            ->assertJsonPath('data.empresa.cotizador.listo', false);

        $this->como($this->token('caja@sa-tab.test'))->getJson($url)->assertForbidden();
    }
}
