<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Jornada extends Model
{
    protected $table = 'jornada';

    public $timestamps = false;

    protected $attributes = ['estado' => 'ABIERTA'];

    protected $fillable = ['user_id', 'vehiculo_id', 'sucursal_id', 'fecha', 'inicio', 'fin', 'km_inicio', 'km_fin', 'estado', 'foto_km_inicio_path', 'foto_km_fin_path'];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'inicio' => 'datetime', 'fin' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function rutas(): HasMany
    {
        return $this->hasMany(Ruta::class);
    }

    public function actas(): HasMany
    {
        return $this->hasMany(ActaVehiculo::class);
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class);
    }

    public function arqueos(): HasMany
    {
        return $this->hasMany(Arqueo::class);
    }
}
