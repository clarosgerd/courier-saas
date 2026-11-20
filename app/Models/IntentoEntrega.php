<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class IntentoEntrega extends Model
{
    protected $table = 'intento_entrega';

    public $timestamps = false;

    protected $attributes = ['modo' => 'DOMICILIO'];

    protected $fillable = [
        'modo', 'tarea_id', 'sucursal_id', 'atendido_por', 'guia_id', 'resultado', 'observaciones',
        'motivo_id', 'receptor_nombre', 'receptor_doc', 'receptor_parentesco', 'punto',
        'distancia_m', 'reprogramada_para', 'ocurrido_en',
    ];

    protected function casts(): array
    {
        return ['distancia_m' => 'decimal:1', 'reprogramada_para' => 'date', 'ocurrido_en' => 'datetime'];
    }

    public function setPuntoAttribute(mixed $value): void
    {
        if (is_array($value)) {
            [$lng, $lat] = [(float) $value[0], (float) $value[1]];
            $value = DB::raw("ST_GeogFromText('POINT({$lng} {$lat})')");
        }

        $this->attributes['punto'] = $value;
    }

    public function tarea(): BelongsTo
    {
        return $this->belongsTo(Tarea::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function atendidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'atendido_por');
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function motivo(): BelongsTo
    {
        return $this->belongsTo(MotivoNoEntrega::class, 'motivo_id');
    }
}
