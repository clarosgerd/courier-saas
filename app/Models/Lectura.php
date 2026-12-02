<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Lectura extends Model
{
    use HasUuids;

    protected $table = 'lectura';

    public $timestamps = false;

    protected $attributes = ['resultado' => 'OK'];

    protected $fillable = [
        'tipo', 'pieza_id', 'contenedor_id', 'almacen_id', 'ubicacion_id',
        'ruta_id', 'minidespacho_id', 'inventario_id', 'user_id', 'codigo_leido', 'resultado', 'leido_en', 'sesion', 'sucursal_id', 'detalle',
    ];

    protected function casts(): array
    {
        return ['leido_en' => 'datetime'];
    }

    public function pieza(): BelongsTo
    {
        return $this->belongsTo(Pieza::class);
    }

    public function contenedor(): BelongsTo
    {
        return $this->belongsTo(Contenedor::class);
    }

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class);
    }

    public function ubicacion(): BelongsTo
    {
        return $this->belongsTo(UbicacionAlmacen::class, 'ubicacion_id');
    }

    public function inventario(): BelongsTo
    {
        return $this->belongsTo(Inventario::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
