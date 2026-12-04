<?php

namespace App\Support\Log;

use Illuminate\Validation\ValidationException;

/** Sin servicio de lectura configurado (falta ANTHROPIC_API_KEY o LECTURA_MANIFIESTOS_DRIVER=no): solo Excel. */
class LectorManifiestoNoConfigurado implements LectorManifiesto
{
    public function leer(string $contenido, string $mime): array
    {
        throw ValidationException::withMessages(['foto' => 'La lectura de manifiestos por foto no está configurada en esta instalación: subí el Excel.']);
    }
}
