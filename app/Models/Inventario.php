<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Inventario extends Model
{
    protected $table = 'inventario';

    public $timestamps = false;

    protected $attributes = ['tipo' => 'TOTAL', 'estado' => 'ABIERTO'];

    protected $fillable = [
        'almacen_id', 'zona_id', 'ubicacion_id', 'tipo', 'estado',
        'iniciado_por', 'iniciado_en', 'cerrado_por', 'cerrado_en', 'observaciones',
    ];

    protected function casts(): array
    {
        return ['iniciado_en' => 'datetime', 'cerrado_en' => 'datetime'];
    }

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class);
    }

    public function zona(): BelongsTo
    {
        return $this->belongsTo(ZonaAlmacen::class, 'zona_id');
    }

    public function ubicacion(): BelongsTo
    {
        return $this->belongsTo(UbicacionAlmacen::class, 'ubicacion_id');
    }

    public function iniciadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'iniciado_por');
    }

    public function cerradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrado_por');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InventarioItem::class);
    }

    /** fn_inventario_abrir() real de Postgres -- carga las piezas que se esperan encontrar. Devuelve cuántas se cargaron. */
    public function abrir(): int
    {
        return (int) DB::selectOne('select fn_inventario_abrir(?) as n', [$this->id])->n;
    }

    /** fn_inventario_leer() real de Postgres -- registra una lectura durante el conteo. Devuelve el resultado (OK/FALTANTE/SOBRANTE/MAL_UBICADA/DESCONOCIDA). */
    public function leer(string $codigoPieza, ?int $ubicacionId): string
    {
        return DB::selectOne('select fn_inventario_leer(?, ?, ?) as r', [$this->id, $codigoPieza, $ubicacionId])->r;
    }
}
