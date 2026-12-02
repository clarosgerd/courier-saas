<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

class Despacho extends Model
{
    protected $table = 'despacho';

    public const UPDATED_AT = null;

    protected $attributes = ['estado' => 'ABIERTO', 'costo' => 0];

    protected $fillable = [
        'numero', 'transportista_id', 'itinerario_id', 'vuelo_id', 'vehiculo_id',
        'sucursal_origen_id', 'sucursal_destino_id', 'guia_transportista', 'salida_en',
        'llegada_estimada', 'costo', 'descripcion', 'estado',
        'recepcion_teorica_en', 'recepcion_teorica_por', 'recepcion_fisica_en', 'recepcion_fisica_por', 'created_by', 'interlinea_awb', 'interlinea_guia_id',
        'recepcion_modo', 'muestra_resultado',
    ];

    protected function casts(): array
    {
        return [
            'salida_en' => 'datetime', 'llegada_estimada' => 'datetime', 'costo' => 'decimal:2',
            'recepcion_teorica_en' => 'datetime', 'recepcion_fisica_en' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Despacho $despacho) {
            // 'DESPACHO' agregado al CHECK de rango_numeracion.tipo en el
            // cutover de ManifestController (antes solo tenía GUIA/AWB/
            // CONTENEDOR/MANIFIESTO).
            $despacho->numero ??= RangoNumeracion::reservarNumero('DESPACHO', $despacho->sucursal_origen_id);
        });
    }

    public function transportista(): BelongsTo
    {
        return $this->belongsTo(Transportista::class);
    }

    public function itinerario(): BelongsTo
    {
        return $this->belongsTo(Itinerario::class);
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class);
    }

    public function vuelo(): BelongsTo
    {
        return $this->belongsTo(Vuelo::class);
    }

    public function sucursalOrigen(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_origen_id');
    }

    public function sucursalDestino(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_destino_id');
    }

    public function manifiestos(): BelongsToMany
    {
        return $this->belongsToMany(Manifiesto::class, 'despacho_manifiesto')->withPivot('orden');
    }

    /** fn_recepcion_teorica() real de Postgres -- devuelve cuántos manifiesto_item pasaron a RECIBIDO_TEORICO. */
    public function recepcionTeorica(int $usuarioId): int
    {
        return (int) DB::selectOne('select fn_recepcion_teorica(?, ?) as n', [$this->numero, $usuarioId])->n;
    }

    /** fn_recepcion_fisica_cerrar() real de Postgres -- devuelve cuántos manifiesto_item quedaron FALTANTE. */
    public function cerrarRecepcionFisica(int $usuarioId): int
    {
        return (int) DB::selectOne('select fn_recepcion_fisica_cerrar(?, ?) as n', [$this->numero, $usuarioId])->n;
    }
}
