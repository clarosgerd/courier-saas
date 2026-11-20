<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlantillaNotificacion extends Model
{
    protected $table = 'plantilla_notificacion';

    public $timestamps = false;

    protected $attributes = ['activa' => true];

    protected $fillable = ['evento', 'canal', 'plantilla_ext', 'cuerpo', 'activa'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    public function notificaciones(): HasMany
    {
        return $this->hasMany(Notificacion::class, 'plantilla_id');
    }
}
