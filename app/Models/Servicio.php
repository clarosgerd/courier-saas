<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Servicio extends Model
{
    // StageADMIN (ADM-07/08): "Último cambio por… el…" en cada pantalla de configuración.
    use LogsActivity;

    // Sin esto, Eloquent pluraliza en inglés ("servicios") -- bug real encontrado
    // con el primer test de esta fase ("relation servicios does not exist"), la
    // tabla real se llama "servicio", singular como el resto del dominio.
    protected $table = 'servicio';

    protected $fillable = [
        'codigo', 'nombre', 'ambito', 'tipo_carga', 'horas_compromiso', 'factor_volumetrico',
        'admite_seguro', 'exige_foto_recojo', 'exige_doc_entrega', 'permite_cambio_fecha',
        'permite_cambio_lugar', 'permite_autorizado', 'cambio_lugar_requiere_aprobacion',
        'max_dias_reprogramar', 'permite_ventana_entrega', 'visible_cliente', 'activo',
        'requiere_habilitacion', 'habilitacion', 'peso_max_pieza_kg',
    ];

    protected function casts(): array
    {
        return [
            'factor_volumetrico' => 'decimal:2',
            'admite_seguro' => 'boolean',
            'requiere_habilitacion' => 'boolean',
            'exige_foto_recojo' => 'boolean',
            'exige_doc_entrega' => 'boolean',
            'permite_cambio_fecha' => 'boolean',
            'permite_cambio_lugar' => 'boolean',
            'permite_autorizado' => 'boolean',
            'cambio_lugar_requiere_aprobacion' => 'boolean',
            'permite_ventana_entrega' => 'boolean',
            'visible_cliente' => 'boolean',
            'activo' => 'boolean',
        ];
    }

    public function tipoCarga(): BelongsTo
    {
        return $this->belongsTo(TipoCarga::class, 'tipo_carga', 'codigo');
    }

    public function tarifarios(): HasMany
    {
        return $this->hasMany(Tarifario::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /**
     * StageCLI: los que puede contratar ese cliente (activos y visibles; los que requieren
     * habilitación, solo si se la dieron).
     */
    public function scopeParaCliente(Builder $q, Cliente $cliente): Builder
    {
        return $q->where('activo', true)->where('visible_cliente', true)
            ->where(fn ($w) => $w->where('requiere_habilitacion', false)
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('cliente_servicio')->whereColumn('cliente_servicio.servicio_id', 'servicio.id')
                    ->where('cliente_servicio.cliente_id', $cliente->id)->where('cliente_servicio.estado', 'ACTIVO')));
    }
}
