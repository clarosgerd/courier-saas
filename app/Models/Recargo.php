<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Recargo extends Model
{
    // StageADMIN (ADM-09): "Último cambio por… el…" en recargos, igual que servicios y tarifarios.
    use LogsActivity;

    protected $table = 'recargo';

    public $timestamps = false;

    protected $fillable = ['codigo', 'nombre', 'tipo', 'valor', 'minimo', 'condicion', 'usa_vigencias', 'activo'];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:4',
            'minimo' => 'decimal:2',
            'condicion' => 'array',
            'usa_vigencias' => 'boolean',
            'activo' => 'boolean',
        ];
    }

    public function vigencias(): HasMany
    {
        return $this->hasMany(RecargoVigencia::class);
    }

    /** El valor real a usar: si usa vigencias, la que esté vigente hoy; si no, el valor fijo de la fila. */
    public function valorVigente(): float
    {
        if (! $this->usa_vigencias) {
            return (float) $this->valor;
        }

        $vigencia = $this->vigencias()
            ->where('vigente_desde', '<=', now())
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', now()))
            ->first();

        return (float) ($vigencia?->valor ?? $this->valor);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }
}
