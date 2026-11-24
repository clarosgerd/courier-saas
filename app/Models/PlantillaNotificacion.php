<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlantillaNotificacion extends Model
{
    protected $table = 'plantilla_notificacion';

    // Solo `updated_at` (ADM-15: "último cambio"); la tabla no tiene created_at.
    public const CREATED_AT = null;

    protected $attributes = ['activa' => true, 'estado_meta' => 'BORRADOR', 'idioma' => 'es'];

    protected $fillable = ['evento', 'canal', 'plantilla_ext', 'idioma', 'cuerpo', 'botones', 'estado_meta', 'activa'];

    protected function casts(): array
    {
        return ['activa' => 'boolean', 'botones' => 'array'];
    }

    public function notificaciones(): HasMany
    {
        return $this->hasMany(Notificacion::class, 'plantilla_id');
    }
}
