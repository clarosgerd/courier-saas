<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;

/** "Último cambio por… el…" (StageADMIN, sección 9 de la spec) -- del activity_log de la empresa. */
class UltimoCambio
{
    /** @return ?array{por: ?string, el: string, descripcion: ?string} */
    public static function de(Model $modelo): ?array
    {
        $ultimo = Activity::forSubject($modelo)->with('causer')->latest('id')->first();

        return $ultimo ? [
            'por' => $ultimo->causer?->name,
            'el' => $ultimo->created_at->toIso8601String(),
            'descripcion' => in_array($ultimo->event, ['precios', 'permisos'], true) ? $ultimo->description : $ultimo->event,
        ] : null;
    }
}
