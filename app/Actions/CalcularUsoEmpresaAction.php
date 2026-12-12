<?php

namespace App\Actions;

use App\Models\Guia;
use App\Models\Tenant;
use App\Support\Calendario\Calendario;

/**
 * StageBACK -- "límites" (4.6) solo mide y reporta, no bloquea: el charter
 * dice "el cobro del SaaS se definirá después" -- sin un modelo de cobro
 * cerrado todavía, bloquear la operación real de una empresa por algo que
 * ni se le factura sería peor que no medir nada. Decisión del usuario.
 *
 * El conteo real vive en la BD propia del tenant (`guia`), no en
 * `central_db` -- hay que cruzar al contexto del tenant para contarlo,
 * mismo patrón ya usado en `CrearEmpresaAction` para crear el admin
 * inicial adentro del tenant recién migrado.
 */
class CalcularUsoEmpresaAction
{
    /** @return array{periodo: string, plan: ?array, guias_creadas: int, excedente: ?int, cargo_excedente_estimado: ?float} */
    public function handle(Tenant $tenant): array
    {
        // El mes de Bolivia: sus bordes como instantes UTC.
        $desde = Calendario::inicioDelMes();
        $hasta = now(Calendario::ZONA)->endOfMonth()->utc();

        tenancy()->initialize($tenant);
        try {
            $guiasCreadas = Guia::whereBetween('created_at', [$desde, $hasta])->count();
        } finally {
            tenancy()->end();
        }

        $plan = $tenant->plan;
        $excedente = $plan ? max(0, $guiasCreadas - $plan->included_shipments) : null;

        return [
            'periodo' => now(Calendario::ZONA)->format('Y-m'),
            'plan' => $plan?->only(['id', 'name', 'included_shipments', 'extra_shipment_price']),
            'guias_creadas' => $guiasCreadas,
            'excedente' => $excedente,
            'cargo_excedente_estimado' => $excedente !== null ? round($excedente * (float) $plan->extra_shipment_price, 2) : null,
        ];
    }
}
