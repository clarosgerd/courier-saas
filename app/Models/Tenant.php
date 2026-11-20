<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains;

    /**
     * Sin este override, VirtualColumn (stancl/tenancy) mete TODO menos 'id' adentro
     * del JSON 'data' -- un bug real encontrado verificando con SQL directo: las
     * columnas reales que agrega esta migración (T05) se veían "funcionar" leyendo
     * por Eloquent (decodeVirtualColumn las reconstruye desde 'data'), pero la
     * columna real en Postgres quedaba NULL siempre. Estas son las únicas columnas
     * reales de `tenants` fuera de 'id'/'created_at'/'updated_at'/'data' -- cualquier
     * atributo nuevo que no esté acá vuelve a caer adentro de 'data' silenciosamente.
     */
    public static function getCustomColumns(): array
    {
        return [
            'id', 'name', 'slug', 'custom_domain', 'plan_id', 'status',
            'branding_config', 'sin_credentials', 'qr_gateway_config',
        ];
    }

    protected function casts(): array
    {
        return [
            'branding_config' => 'array',
            // Nunca en texto plano -- credenciales reales de SIN/pasarela QR de la empresa.
            'sin_credentials' => 'encrypted',
            'qr_gateway_config' => 'encrypted',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * "EMP" de los códigos EMP-GUIA-PIEZA/TOTAL (sección 6.1 de STAGE-CARGO,
     * fase 2) -- el .sql original usa `tenant.sigla`, una columna de 3 letras
     * validada y única en toda la plataforma (es Admin SaaS, fuera de alcance
     * de esta migración). Se deriva del slug/id del tenant en su lugar; si en
     * el futuro se necesita una sigla real administrable, se agrega esa
     * columna y este método pasa a leerla.
     */
    public function siglaOperativa(): string
    {
        $base = strtoupper(preg_replace('/[^A-Za-z]/', '', $this->slug ?? $this->id ?? 'EMP'));

        return $base === '' ? 'EMP' : str_pad(substr($base, 0, 3), 3, 'X');
    }
}
