<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * T68 del plan: "tarea programada (Laravel Scheduler) archiva logs mayores a
 * 12 meses a almacenamiento frío... comprimidos" (charter, 2.4 Retención).
 *
 * Corre dos veces por el Scheduler (routes/console.php): una vez por tenant
 * (`tenants:run logs:archive`, archiva `activity_log` + `notification_logs`
 * de ESE tenant) y una vez sola para `central_db.activity_log` -- mismo
 * comando, detecta solo qué tablas existen en la conexión activa en ese
 * momento (`Schema::hasTable`), no hace falta un comando separado por caso.
 */
class ArchiveLogsCommand extends Command
{
    private const TABLAS_CANDIDATAS = ['activity_log', 'notification_logs'];

    protected $signature = 'logs:archive {--months=12 : Antigüedad mínima en meses para archivar}';

    protected $description = 'Archiva a almacenamiento frío (comprimido) y borra de la tabla en caliente las filas más viejas que X meses';

    public function handle(): int
    {
        $corte = now()->subMonths((int) $this->option('months'));

        foreach (self::TABLAS_CANDIDATAS as $tabla) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }

            $this->archivarTabla($tabla, $corte);
        }

        return self::SUCCESS;
    }

    private function archivarTabla(string $tabla, Carbon $corte): void
    {
        $query = DB::table($tabla)->where('created_at', '<', $corte);
        $cantidad = $query->count();

        if ($cantidad === 0) {
            $this->info("{$tabla}: nada más viejo que {$corte->toDateString()}.");

            return;
        }

        // En bloques, no todo de un tirón -- un activity_log de años puede ser
        // millones de filas, cargarlas todas en memoria de una vez no escala.
        $filas = collect();
        $query->orderBy('id')->chunkById(1000, function ($chunk) use (&$filas) {
            $filas = $filas->concat($chunk);
        });

        $contenido = gzencode($filas->values()->toJson(), 9);
        $tenantId = tenancy()->initialized ? tenant('id') : 'central';
        $archivo = "logs/{$tabla}/{$tenantId}-{$corte->format('Y-m')}-".now()->format('YmdHis').'.json.gz';

        Storage::disk('cold_storage')->put($archivo, $contenido);

        DB::table($tabla)->where('created_at', '<', $corte)->delete();

        $this->info("{$tabla}: {$cantidad} filas archivadas en cold_storage://{$archivo} y borradas de la tabla en caliente.");
    }
}
