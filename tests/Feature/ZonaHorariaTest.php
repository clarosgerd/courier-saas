<?php

namespace Tests\Feature;

use App\Support\Cli\EnviosCliente;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * PHP y Postgres trabajan en UTC: la sesión de la base no hereda la zona del servidor (La Paz), así
 * los dígitos que escribe la aplicación se leen igual, y `now()` de la base coincide con el de PHP.
 */
class ZonaHorariaTest extends StageAdminTestCase
{
    public function test_la_sesion_de_postgres_esta_en_utc_en_central_y_en_la_empresa(): void
    {
        $this->assertSame('UTC', DB::selectOne("SELECT current_setting('TimeZone') AS z")->z);

        $this->empresa('test-zona-horaria');
        $this->tenant->run(function () {
            $this->assertSame('UTC', DB::selectOne("SELECT current_setting('TimeZone') AS z")->z);
            // Lo que escribe PHP sin zona vuelve con los mismos dígitos.
            $this->assertStringStartsWith('2026-12-01 13:30:00', DB::selectOne("SELECT '2026-12-01 13:30:00'::timestamptz::text AS t")->t);
        });
    }

    public function test_stagecli_muestra_los_instantes_en_hora_de_bolivia(): void
    {
        $this->assertSame('2026-12-01 09:30', EnviosCliente::local('2026-12-01 13:30:00'));
        $this->assertSame('2026-12-01 09:30', EnviosCliente::local('2026-12-01 13:30:00+00'));
        $this->assertSame('2026-11-30 22:15', EnviosCliente::local('2026-12-01 02:15:00'));
        $this->assertNull(EnviosCliente::local(null));
    }
}
