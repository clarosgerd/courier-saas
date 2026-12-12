<?php

namespace App\Console\Commands;

use App\Support\Facturacion\ColaFacturas;
use Illuminate\Console\Command;

/**
 * ADM-13 -- reenvía las facturas trabadas o sin respuesta de ERPbo DENTRO de una empresa
 * (`tenants:run facturas:barrer`, agendado cada 5 minutos). Ver `ColaFacturas`.
 */
class BarrerFacturasCommand extends Command
{
    protected $signature = 'facturas:barrer';

    protected $description = 'Reenvía las facturas trabadas en ENVIADA, las que no salieron y las que ERPbo no respondió (por empresa).';

    public function handle(ColaFacturas $cola): int
    {
        if (! tenancy()->initialized) {
            $this->error('Correlo por empresa: php artisan tenants:run facturas:barrer');

            return self::FAILURE;
        }

        $r = $cola->barrer();
        $sin = match ($r['sin_en_linea']) {
            true => ' SIN en línea.', false => ' SIN fuera de línea: quedan en cola.', null => '',
        };
        $this->info(tenant('id').": {$r['trabadas']} trabada(s), {$r['sin_enviar']} sin enviar, {$r['sin_conexion']} sin respuesta de ERPbo.{$sin}");

        return self::SUCCESS;
    }
}
