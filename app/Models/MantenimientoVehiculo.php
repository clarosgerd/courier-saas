<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADM-06 F2 -- mantenimiento preventivo o correctivo, con el próximo por km y/o fecha. */
class MantenimientoVehiculo extends Model
{
    protected $table = 'mantenimiento_vehiculo';

    protected $fillable = ['vehiculo_id', 'tipo', 'descripcion', 'fecha', 'km', 'costo', 'taller', 'proximo_km', 'proxima_fecha', 'created_by'];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'proxima_fecha' => 'date', 'costo' => 'decimal:2', 'km' => 'integer', 'proximo_km' => 'integer'];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class);
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
