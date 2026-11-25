<?php

namespace App\Console\Commands;

use App\Support\Excepciones\MotorExcepciones;
use Illuminate\Console\Command;

/**
 * ADM-16 -- corre el motor de reglas de excepción DENTRO de una empresa
 * (`tenants:run excepciones:evaluar`, agendado cada 15 minutos).
 */
class EvaluarExcepcionesCommand extends Command
{
    protected $signature = 'excepciones:evaluar {--tipo=* : Solo estos tipos (ej. SIN_LECTURA)} {--sin-aviso : No manda los correos al rol de cada regla}';

    protected $description = 'Evalúa las reglas de excepción activas: abre, escala y cierra excepciones (por empresa).';

    public function handle(MotorExcepciones $motor): int
    {
        if (! tenancy()->initialized) {
            $this->error('Correlo por empresa: php artisan tenants:run excepciones:evaluar');

            return self::FAILURE;
        }

        $r = $motor->evaluar($this->option('tipo') ?: null, notificar: ! $this->option('sin-aviso'));
        $this->info(tenant('id').": {$r['nuevas']} nueva(s), {$r['escaladas']} escalada(s), {$r['cerradas']} cerrada(s).");

        return self::SUCCESS;
    }
}
