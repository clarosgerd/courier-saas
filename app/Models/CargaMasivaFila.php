<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una fila de la carga masiva: sus celdas, la validación y la guía creada. */
class CargaMasivaFila extends Model
{
    protected $table = 'carga_masiva_fila';

    protected $fillable = ['carga_id', 'nro_fila', 'datos', 'estado', 'mensajes', 'total', 'guia_id', 'error_creacion'];

    protected function casts(): array
    {
        return ['datos' => 'array', 'mensajes' => 'array', 'total' => 'decimal:2'];
    }

    public function carga(): BelongsTo
    {
        return $this->belongsTo(CargaMasiva::class, 'carga_id');
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }
}
