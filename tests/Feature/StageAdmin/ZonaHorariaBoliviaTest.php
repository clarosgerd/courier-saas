<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Support\Calendario\Calendario;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Hoy" es el día de Bolivia aunque PHP y Postgres trabajen en UTC: de 20:00 a 24:00 en La Paz la
 * fecha UTC ya es la del día siguiente. Todas las pruebas corren a las 22:30 del 11/12 en La Paz.
 */
class ZonaHorariaBoliviaTest extends StageAdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-12 02:30:00', 'UTC'));
    }

    public function test_calendario_da_el_dia_de_bolivia_de_noche(): void
    {
        $this->assertSame('2026-12-12', today()->toDateString()); // el problema: today() es UTC
        $this->assertSame('2026-12-11', Calendario::hoy());
        $this->assertSame('2026-12-11', Calendario::dia()->toDateString());
        $this->assertSame('2026-12-11 04:00:00', Calendario::inicioDelDia()->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', Calendario::inicioDelDia()->getTimezone()->getName());
        $this->assertSame('2026-12-20 04:00:00', Calendario::inicioDelDia('2026-12-20')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01 04:00:00', Calendario::inicioDelMes()->format('Y-m-d H:i:s'));
    }

    public function test_dia_sql_sirve_para_timestamp_y_timestamptz(): void
    {
        $this->empresa('test-sa-zona-sql');
        $this->tenant->run(function () {
            $sinZona = DB::selectOne('select '.Calendario::diaSql("'2026-12-12 02:30:00'::timestamp").' as d')->d;
            $conZona = DB::selectOne('select '.Calendario::diaSql("'2026-12-12 02:30:00+00'::timestamptz").' as d')->d;
            $this->assertSame('2026-12-11', substr((string) $sinZona, 0, 10));
            $this->assertSame('2026-12-11', substr((string) $conZona, 0, 10));

            // Las funciones de la base comparan contra el día de Bolivia, no contra current_date (UTC).
            foreach (['fn_valida_cambio_destinatario()', 'fn_valida_seguridad_vuelo()'] as $fn) {
                $def = (string) DB::selectOne('select pg_get_functiondef(?::regprocedure) as d', [$fn])->d;
                $this->assertStringNotContainsString('current_date', $def, $fn);
                $this->assertStringContainsString("(now() AT TIME ZONE 'America/La_Paz')::date", $def, $fn);
            }
        });
    }

    public function test_la_guia_de_la_noche_cuenta_en_su_dia_de_bolivia(): void
    {
        $this->empresa('test-sa-zona-rep');
        $this->usuario('admin@sa-zona.test');
        $this->tenant->run(fn () => (new CreateGuiaAction)->handle([
            'sender_name' => 'Tienda', 'sender_phone' => '70000001', 'sender_address' => 'x', 'recipient_name' => 'D', 'recipient_phone' => '7',
            'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]));
        tenancy()->end();
        $admin = $this->token('admin@sa-zona.test');
        $r = "{$this->base}/admin/reportes/envios-periodo";

        // Por defecto el rango termina hoy en Bolivia (11/12) e incluye la guía de las 22:30.
        $this->como($admin)->getJson($r)->assertOk()->assertJsonCount(1, 'data.filas')
            ->assertJsonPath('data.filas.0.fecha', '2026-12-11 22:30');
        $this->como($admin)->getJson("{$r}?desde=2026-12-11&hasta=2026-12-11")->assertOk()->assertJsonCount(1, 'data.filas');
        $this->como($admin)->getJson("{$r}?desde=2026-12-12&hasta=2026-12-12")->assertOk()->assertJsonCount(0, 'data.filas');

        // El tablero la cuenta el 11 en la serie diaria.
        $serie = collect($this->como($admin)->getJson("{$this->base}/admin/tablero?desde=2026-12-11&hasta=2026-12-11")->assertOk()
            ->json('data.graficos.envios_por_dia'))->keyBy('fecha');
        $this->assertSame(1, $serie['2026-12-11']['envios'] ?? null);
    }

    public function test_el_scheduler_usa_la_hora_de_bolivia(): void
    {
        $this->assertSame('America/La_Paz', config('app.schedule_timezone'));
        $recojos = collect(app(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains((string) $e->command, 'recojos:generar-programados'));
        $this->assertSame('0 5 * * *', $recojos->expression);
        $this->assertSame('America/La_Paz', (string) $recojos->timezone);
    }
}
