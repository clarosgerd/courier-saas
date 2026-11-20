<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class GuiaTramo extends Model
{
    protected $table = 'guia_tramo';

    public $timestamps = false;

    protected $attributes = ['estado' => 'PLANIFICADO'];

    protected $fillable = [
        'guia_id', 'orden', 'sucursal_desde_id', 'sucursal_hasta_id', 'itinerario_id', 'despacho_id',
        'estado', 'eta_salida', 'eta_llegada', 'salida_real', 'llegada_real',
    ];

    protected function casts(): array
    {
        return ['eta_salida' => 'datetime', 'eta_llegada' => 'datetime', 'salida_real' => 'datetime', 'llegada_real' => 'datetime'];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function sucursalDesde(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_desde_id');
    }

    public function sucursalHasta(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_hasta_id');
    }

    public function itinerario(): BelongsTo
    {
        return $this->belongsTo(Itinerario::class);
    }

    public function despacho(): BelongsTo
    {
        return $this->belongsTo(Despacho::class);
    }

    /**
     * fn_plan_tramos() real de Postgres -- camino más rápido entre 2
     * sucursales sobre los itinerarios activos (CTE recursivo).
     *
     * @return list<array{orden: int, sucursal_desde_id: int, sucursal_hasta_id: int, itinerario_id: int, minutos: int}>
     */
    public static function planificar(int $origenId, int $destinoId, int $maxTramos = 4): array
    {
        return DB::select('select * from fn_plan_tramos(?, ?, ?)', [$origenId, $destinoId, $maxTramos]);
    }
}
