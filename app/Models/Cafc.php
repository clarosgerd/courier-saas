<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Talonario de facturas de contingencia autorizado por el SIN (CAFC): código y rango de números.
 * Las facturas manuales que salen de él se registran en StageADMIN y se regularizan en ERPbo.
 */
class Cafc extends Model
{
    protected $table = 'cafc';

    protected $fillable = ['codigo', 'descripcion', 'sucursal_id', 'numero_desde', 'numero_hasta', 'activo'];

    protected function casts(): array
    {
        return ['numero_desde' => 'integer', 'numero_hasta' => 'integer', 'activo' => 'boolean'];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    /** Facturas registradas con un número de este talonario. */
    public function facturas()
    {
        return Factura::where('cafc', $this->codigo)->whereNotNull('numero_cafc');
    }

    /** El próximo número libre (después del más alto usado); null si el talonario se terminó. */
    public function siguiente(): ?int
    {
        $max = $this->facturas()->max('numero_cafc');
        $n = $max === null ? $this->numero_desde : max((int) $max + 1, $this->numero_desde);

        return $n <= $this->numero_hasta ? $n : null;
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        $usados = $this->facturas()->count();

        return [
            'id' => $this->id, 'codigo' => $this->codigo, 'descripcion' => $this->descripcion,
            'sucursal' => $this->sucursal ? ['id' => $this->sucursal->id, 'abreviatura' => $this->sucursal->abreviatura, 'nombre' => $this->sucursal->name] : null,
            'numero_desde' => $this->numero_desde, 'numero_hasta' => $this->numero_hasta, 'activo' => $this->activo,
            /** Facturas manuales ya registradas con este talonario. */
            'usados' => $usados,
            /** Próximo número libre (null si se terminó). */
            'siguiente' => $this->siguiente(),
        ];
    }
}
