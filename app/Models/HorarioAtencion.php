<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Franja de atención de una sucursal: día 1 (lunes) a 7 (domingo). Puede haber varias por día (turno partido). */
class HorarioAtencion extends Model
{
    protected $table = 'horario_atencion';

    public $timestamps = false;

    protected $fillable = ['branch_id', 'dia_semana', 'hora_desde', 'hora_hasta'];

    protected function casts(): array
    {
        return ['dia_semana' => 'integer'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
