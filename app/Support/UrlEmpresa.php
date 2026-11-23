<?php

namespace App\Support;

/**
 * URL absoluta hacia el dominio de una empresa, armada desde `app.url` (mismo esquema y puerto)
 * -- para usar fuera del request de esa empresa: correos, StageBACK.
 */
class UrlEmpresa
{
    public static function para(string $dominio, string $path = '/'): string
    {
        $base = parse_url(config('app.url'));
        $puerto = isset($base['port']) ? ':'.$base['port'] : '';

        return ($base['scheme'] ?? 'https').'://'.$dominio.$puerto.'/'.ltrim($path, '/');
    }
}
