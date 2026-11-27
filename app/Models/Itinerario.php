<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Itinerario extends Model
{
    protected $table = 'itinerario';

    public $timestamps = false;

    protected $fillable = ['transportista_id', 'sucursal_origen_id', 'sucursal_destino_id', 'dias_semana', 'hora_salida', 'hora_corte', 'minutos_transito', 'vigente_desde', 'vigente_hasta', 'activo', 'costo'];

    protected function casts(): array
    {
        return ['vigente_desde' => 'date', 'vigente_hasta' => 'date', 'activo' => 'boolean'];
    }

    // Mismo motivo que VentanaRecojo::dias_semana (fase 5) -- smallint[] real
    // de Postgres, el cast 'array' de Eloquent produciría JSON inválido.
    public function setDiasSemanaAttribute(array $value): void
    {
        $this->attributes['dias_semana'] = '{'.implode(',', $value).'}';
    }

    public function getDiasSemanaAttribute(?string $value): array
    {
        return $value ? array_map('intval', explode(',', trim($value, '{}'))) : [];
    }

    public function transportista(): BelongsTo
    {
        return $this->belongsTo(Transportista::class);
    }

    public function sucursalOrigen(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_origen_id');
    }

    public function sucursalDestino(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_destino_id');
    }
}
