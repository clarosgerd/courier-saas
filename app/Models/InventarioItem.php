<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Solo de lectura en la práctica -- las filas las crean fn_inventario_abrir()/fn_inventario_leer(), no Eloquent::create(). */
class InventarioItem extends Model
{
    protected $table = 'inventario_item';

    public $timestamps = false;

    protected $fillable = ['inventario_id', 'pieza_id', 'esperado', 'encontrado', 'ubicacion_esperada_id', 'ubicacion_encontrada_id', 'leido_en'];

    protected function casts(): array
    {
        return ['esperado' => 'boolean', 'encontrado' => 'boolean', 'leido_en' => 'datetime'];
    }

    public function inventario(): BelongsTo
    {
        return $this->belongsTo(Inventario::class);
    }

    public function pieza(): BelongsTo
    {
        return $this->belongsTo(Pieza::class);
    }

    public function ubicacionEsperada(): BelongsTo
    {
        return $this->belongsTo(UbicacionAlmacen::class, 'ubicacion_esperada_id');
    }

    public function ubicacionEncontrada(): BelongsTo
    {
        return $this->belongsTo(UbicacionAlmacen::class, 'ubicacion_encontrada_id');
    }
}
