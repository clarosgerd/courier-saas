<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADM-06 F2 -- checklist del vehículo al iniciar la jornada (MSG-02). */
class InspeccionVehiculo extends Model
{
    protected $table = 'inspeccion_vehiculo';

    public $timestamps = false;

    protected $fillable = ['jornada_id', 'vehiculo_id', 'user_id', 'checklist', 'apto', 'observaciones', 'foto_path', 'realizada_en'];

    protected function casts(): array
    {
        return ['checklist' => 'array', 'apto' => 'boolean', 'realizada_en' => 'datetime'];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return list<string> ítems marcados "No" */
    public function fallas(): array
    {
        return array_keys(array_filter($this->checklist ?? [], fn ($ok) => ! $ok));
    }
}
