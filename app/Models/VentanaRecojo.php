<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VentanaRecojo extends Model
{
    protected $table = 'ventana_recojo';

    public const UPDATED_AT = null;

    protected $fillable = ['cliente_id', 'direccion_id', 'tipo', 'dias_semana', 'hora_desde', 'hora_hasta', 'user_id', 'vigente_desde', 'vigente_hasta', 'activa', 'asignada_por'];

    protected function casts(): array
    {
        return ['vigente_desde' => 'date', 'vigente_hasta' => 'date', 'activa' => 'boolean'];
    }

    // `dias_semana` es smallint[] real de Postgres, no JSON -- el cast nativo
    // 'array' de Eloquent hace json_encode/json_decode ("[1,3,5]"), que no es
    // sintaxis de array de Postgres ("{1,3,5}") y revienta el INSERT. Bug real
    // encontrado con el primer test de esta fase.
    public function setDiasSemanaAttribute(array $value): void
    {
        $this->attributes['dias_semana'] = '{'.implode(',', $value).'}';
    }

    public function getDiasSemanaAttribute(?string $value): array
    {
        return $value ? array_map('intval', explode(',', trim($value, '{}'))) : [];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function direccion(): BelongsTo
    {
        return $this->belongsTo(Direccion::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function asignadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asignada_por');
    }

    public function solicitudes(): HasMany
    {
        return $this->hasMany(SolicitudRecojo::class, 'ventana_recojo_id');
    }
}
