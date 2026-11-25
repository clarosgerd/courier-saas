<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Vehiculo extends Model
{
    // StageADMIN (ADM-06): "Último cambio por… el…".
    use LogsActivity;

    protected $table = 'vehiculo';

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    protected $fillable = [
        'sucursal_id', 'placa', 'tipo_transporte', 'descripcion', 'marca', 'modelo', 'anio',
        'capacidad_kg', 'caja_largo_cm', 'caja_ancho_cm', 'caja_alto_cm', 'capacidad_m3', 'es_propio', 'activo',
    ];

    protected function casts(): array
    {
        return [
            'capacidad_kg' => 'decimal:2',
            'caja_largo_cm' => 'decimal:1',
            'caja_ancho_cm' => 'decimal:1',
            'caja_alto_cm' => 'decimal:1',
            'capacidad_m3' => 'decimal:3',
            'es_propio' => 'boolean',
            'activo' => 'boolean',
        ];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function tipoTransporte(): BelongsTo
    {
        return $this->belongsTo(TipoTransporte::class, 'tipo_transporte', 'codigo');
    }

    /** ADM-06: historial de mensajeros asignados. */
    public function asignaciones(): HasMany
    {
        return $this->hasMany(VehiculoAsignacion::class)->orderByDesc('desde');
    }

    public function inspecciones(): HasMany
    {
        return $this->hasMany(InspeccionVehiculo::class)->latest('realizada_en');
    }

    public function mantenimientos(): HasMany
    {
        return $this->hasMany(MantenimientoVehiculo::class)->orderByDesc('fecha')->orderByDesc('id');
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(DocumentoVehiculo::class)->orderBy('vence_en');
    }

    public function jornadas(): HasMany
    {
        return $this->hasMany(Jornada::class);
    }
}
