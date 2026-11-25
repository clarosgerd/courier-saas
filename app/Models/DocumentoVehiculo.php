<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADM-06 F2 -- documento del vehículo con vencimiento (SOAT, inspección técnica, seguro...). */
class DocumentoVehiculo extends Model
{
    protected $table = 'documento_vehiculo';

    protected $fillable = ['vehiculo_id', 'tipo', 'numero', 'emitido_en', 'vence_en', 'archivo_path', 'observaciones'];

    protected function casts(): array
    {
        return ['emitido_en' => 'date', 'vence_en' => 'date'];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class);
    }
}
