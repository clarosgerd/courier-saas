<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Tarea extends Model
{
    protected $table = 'tarea';

    public const UPDATED_AT = null;

    protected $attributes = ['estado' => 'PENDIENTE'];

    protected $fillable = [
        'tipo', 'guia_id', 'solicitud_id', 'ruta_id', 'orden', 'user_id', 'punto',
        'ventana_desde', 'ventana_hasta', 'eta', 'estado', 'asignada_en', 'atendida_en', 'cerrada_en', 'observaciones',
    ];

    protected function casts(): array
    {
        return [
            'ventana_desde' => 'datetime', 'ventana_hasta' => 'datetime', 'eta' => 'datetime',
            'asignada_en' => 'datetime', 'atendida_en' => 'datetime', 'cerrada_en' => 'datetime',
        ];
    }

    public function setPuntoAttribute(mixed $value): void
    {
        if (is_array($value)) {
            [$lng, $lat] = [(float) $value[0], (float) $value[1]];
            $value = DB::raw("ST_GeogFromText('POINT({$lng} {$lat})')");
        }

        $this->attributes['punto'] = $value;
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(SolicitudRecojo::class, 'solicitud_id');
    }

    public function ruta(): BelongsTo
    {
        return $this->belongsTo(Ruta::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
