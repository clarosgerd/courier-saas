<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Seguro opcional por guía (sección 8 del .sql). El trigger que valida que el
 * `servicio` admita seguro (`fn_guia_valida_seguro`, sobre `guia`) y el que
 * exige que la suma de `guia_seguro_item` cuadre con `valor_asegurado` para
 * categoría ELECTRONICO (`fn_valida_seguro_electronico`, CONSTRAINT TRIGGER
 * diferida) se agregaron en la fase 3 (`create_tarifa_functions_and_seguro_triggers`),
 * ya activos en la BD. Wiring de aplicación (`CreateGuiaAction::asegurar()`)
 * agregado después de la fase 10 -- ver `SeguroResolver`.
 */
class GuiaSeguro extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'guia_seguro';

    protected $primaryKey = 'guia_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['guia_id', 'categoria', 'aseguradora', 'nro_certificado', 'valor_asegurado', 'tasa', 'prima', 'contenido'];

    protected function casts(): array
    {
        return ['valor_asegurado' => 'decimal:2', 'tasa' => 'decimal:4', 'prima' => 'decimal:2'];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class, 'guia_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GuiaSeguroItem::class, 'guia_id', 'guia_id');
    }
}
