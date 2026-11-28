<?php

namespace App\Console\Commands;

use App\Support\Log\DevolucionesCustodia;
use Illuminate\Console\Command;

/** LOG-14: custodias vencidas (por empresa: `tenants:run custodia:vencer`). DEVOLVER inicia la devolución; el resto queda por confirmar. */
class VencerCustodiasCommand extends Command
{
    protected $signature = 'custodia:vencer';

    protected $description = 'Procesa las custodias vencidas: inicia la devolución de las que tienen acción DEVOLVER.';

    public function handle(DevolucionesCustodia $dc): int
    {
        $n = $dc->vencer();
        $this->info("Custodias vencidas: {$n['devueltas']} devuelta(s), {$n['por_confirmar']} por confirmar (destruir o rematar).");

        return self::SUCCESS;
    }
}
