<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** T68 del plan: archivado de logs > 12 meses a almacenamiento frío (Scheduler). */
class ArchiveLogsCommandTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_archiva_lo_viejo_borra_de_la_tabla_en_caliente_y_deja_lo_reciente(): void
    {
        $tenant = $this->createTenant('test-archive-logs');
        tenancy()->initialize($tenant);

        DB::table('activity_log')->insert([
            'log_name' => 'default', 'description' => 'viejo', 'properties' => '{}',
            'created_at' => now()->subMonths(14), 'updated_at' => now()->subMonths(14),
        ]);
        DB::table('activity_log')->insert([
            'log_name' => 'default', 'description' => 'reciente', 'properties' => '{}',
            'created_at' => now()->subMonths(2), 'updated_at' => now()->subMonths(2),
        ]);
        DB::table('notification_logs')->insert([
            'channel' => 'mail', 'recipient' => 'viejo@test.test', 'status' => 'sent',
            'created_at' => now()->subMonths(13),
        ]);

        $this->artisan('logs:archive')->assertExitCode(0);

        $this->assertSame(1, DB::table('activity_log')->count());
        $this->assertSame('reciente', DB::table('activity_log')->first()->description);
        $this->assertSame(0, DB::table('notification_logs')->count());

        $archivoActivityLog = collect(Storage::disk('cold_storage')->allFiles('logs/activity_log'))->first();
        $this->assertNotNull($archivoActivityLog, 'Tiene que haber dejado un archivo comprimido real.');

        $contenido = json_decode(gzdecode(Storage::disk('cold_storage')->get($archivoActivityLog)), true);
        $this->assertCount(1, $contenido);
        $this->assertSame('viejo', $contenido[0]['description']);

        Storage::disk('cold_storage')->deleteDirectory('logs');
    }

    public function test_sin_nada_viejo_no_crea_ningun_archivo(): void
    {
        $tenant = $this->createTenant('test-archive-logs-vacio');
        tenancy()->initialize($tenant);

        DB::table('activity_log')->insert([
            'log_name' => 'default', 'description' => 'reciente', 'properties' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('logs:archive')->assertExitCode(0);

        $this->assertSame(1, DB::table('activity_log')->count());
        $this->assertEmpty(Storage::disk('cold_storage')->allFiles('logs'));
    }

    public function test_respeta_la_antiguedad_configurable(): void
    {
        $tenant = $this->createTenant('test-archive-logs-meses');
        tenancy()->initialize($tenant);

        DB::table('activity_log')->insert([
            'log_name' => 'default', 'description' => 'de hace 3 meses', 'properties' => '{}',
            'created_at' => now()->subMonths(3), 'updated_at' => now()->subMonths(3),
        ]);

        $this->artisan('logs:archive', ['--months' => 1])->assertExitCode(0);

        $this->assertSame(0, DB::table('activity_log')->count());

        Storage::disk('cold_storage')->deleteDirectory('logs');
    }
}
