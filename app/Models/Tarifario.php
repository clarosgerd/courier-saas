<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Tarifario extends Model
{
    // StageADMIN (ADM-07/08): "Último cambio por… el…" en cada pantalla de configuración.
    use LogsActivity;

    protected $table = 'tarifario';

    public const UPDATED_AT = 'updated_at';

    public const CREATED_AT = 'created_at';

    protected $fillable = [
        'nombre', 'servicio_id', 'tipo_cliente_id', 'metodo', 'moneda',
        'vigente_desde', 'vigente_hasta', 'activo', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'vigente_desde' => 'date',
            'vigente_hasta' => 'date',
            'activo' => 'boolean',
        ];
    }

    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Servicio::class);
    }

    public function tipoCliente(): BelongsTo
    {
        return $this->belongsTo(TipoCliente::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function rangos(): HasMany
    {
        return $this->hasMany(TarifaRango::class);
    }

    public function distancias(): HasMany
    {
        return $this->hasMany(TarifaDistancia::class);
    }

    /** Vigente hoy y activo -- lo que fn_peso_tarifable/TarifaResolver necesitan para elegir uno. */
    public function scopeVigente($query)
    {
        return $query->where('activo', true)
            ->where('vigente_desde', '<=', now())
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', now()));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }
}
