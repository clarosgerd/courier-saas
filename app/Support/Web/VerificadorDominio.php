<?php

namespace App\Support\Web;

/**
 * Lee los registros TXT de un nombre (para verificar el dominio propio del sitio). Aparte para poder
 * reemplazarlo en las pruebas.
 */
class VerificadorDominio
{
    /** @return list<string> */
    public function txt(string $host): array
    {
        $registros = @dns_get_record($host, DNS_TXT) ?: [];

        return array_values(array_filter(array_map(fn ($r) => $r['txt'] ?? null, $registros)));
    }
}
