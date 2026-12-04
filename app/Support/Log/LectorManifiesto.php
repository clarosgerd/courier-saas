<?php

namespace App\Support\Log;

use Illuminate\Validation\ValidationException;

/**
 * LOG-20 por foto: lee las filas de un manifiesto escrito a mano o impreso (una foto) con las columnas
 * de la plantilla de importación. Cada fila trae su nivel de confianza de lectura (0 a 1); una persona
 * tiene que revisarlas todas antes de crear las guías.
 */
interface LectorManifiesto
{
    /**
     * @return list<array{datos: array<string, string>, confianza: float}>
     *
     * @throws ValidationException si no se puede leer la foto
     */
    public function leer(string $contenido, string $mime): array;
}
