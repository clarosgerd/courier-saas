<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Contratos de la API (OpenAPI, `storage/openapi/`) y colecciones de Postman (`docs/postman/`): lo
 * que usa el frontend. Se regeneran desde el código con Scramble.
 *
 * - Sin opciones: regenera todo (después de cambiar una ruta, un request o una respuesta).
 * - `--verificar`: genera los contratos OpenAPI aparte y falla si difieren de los del repositorio.
 *   Lo corre el CI: un cambio en la API sin su contrato regenerado no entra a main. (Las colecciones
 *   de Postman no se comparan: llevan ids y fechas nuevas en cada exportación.)
 *
 * Los entornos de Postman (`*-local.postman_environment.json`) no se tocan: cada uno ajusta su baseUrl.
 */
class ContratosApiCommand extends Command
{
    /** API de Scramble => colección de Postman (null: sin colección). `default` es tenant-api.json. */
    private const APIS = [
        'default' => null, 'admin-saas' => null, 'stageadmin' => 'StageADMIN', 'stageair' => 'StageAIR', 'stageweb' => 'StageWEB',
        'stagebox' => 'StageBOX', 'stagemessenger' => 'StageMESSENGER', 'stagelog' => 'StageLOG', 'stagecli' => 'StageCLI',
    ];

    protected $signature = 'api:contratos {--verificar : No escribe nada: falla si los contratos del repositorio no están al día}';

    protected $description = 'Regenera (o verifica) los contratos OpenAPI y las colecciones de Postman';

    public function handle(): int
    {
        $verificar = (bool) $this->option('verificar');
        $tmp = storage_path('app/contratos-'.getmypid());
        File::ensureDirectoryExists("{$tmp}/openapi");
        $distintos = [];

        try {
            foreach (self::APIS as $api => $coleccion) {
                $archivo = $api === 'default' ? 'tenant-api.json' : "{$api}-api.json";
                $destino = $verificar ? "{$tmp}/openapi/{$archivo}" : storage_path("openapi/{$archivo}");
                $this->line("OpenAPI {$archivo}…");
                $this->artisanAparte(['scramble:export', ...($api === 'default' ? [] : ["--api={$api}"]), "--path={$destino}"]);
                if ($verificar && ! $this->iguales($destino, storage_path("openapi/{$archivo}"))) {
                    $distintos[] = "storage/openapi/{$archivo}";
                }
                // Postman lleva ids y fechas nuevas en cada exportación: se regenera, pero no se compara.
                if ($coleccion && ! $verificar) {
                    $entorno = base_path("docs/postman/{$coleccion}-local.postman_environment.json");
                    $antes = File::exists($entorno) ? File::get($entorno) : null;
                    $this->artisanAparte(['postman:exportar', $api, "--contrato={$destino}"]);
                    if ($antes !== null) {
                        File::put($entorno, $antes);
                    }
                }
            }
        } finally {
            File::deleteDirectory($tmp);
        }

        if ($verificar && $distintos) {
            $this->error('La API cambió y estos contratos no están regenerados:');
            foreach ($distintos as $d) {
                $this->line("  - {$d}");
            }
            $this->line('Correr `php artisan api:contratos` y commitear los archivos.');

            return self::FAILURE;
        }
        $this->info($verificar ? 'Contratos al día.' : 'Contratos y colecciones regenerados.');

        return self::SUCCESS;
    }

    /** Cada exportación en su propio proceso: el contrato completo necesita más memoria que la de un request. */
    private function artisanAparte(array $argumentos): void
    {
        Process::path(base_path())->timeout(900)
            ->run([PHP_BINARY, '-d', 'memory_limit=2G', 'artisan', ...$argumentos])->throw();
    }

    private function iguales(string $a, string $b): bool
    {
        return File::exists($a) && File::exists($b)
            && json_decode(File::get($a), true) === json_decode(File::get($b), true);
    }
}
