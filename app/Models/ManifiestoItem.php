<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ManifiestoItem extends Model
{
    protected $table = 'manifiesto_item';

    public $timestamps = false;

    protected $attributes = ['estado' => 'CARGADO'];

    protected $fillable = ['manifiesto_id', 'contenedor_id', 'pieza_id', 'estado', 'recibido_teorico_en', 'recibido_fisico_en', 'recibido_fisico_por'];

    protected function casts(): array
    {
        return ['recibido_teorico_en' => 'datetime', 'recibido_fisico_en' => 'datetime'];
    }

    public function manifiesto(): BelongsTo
    {
        return $this->belongsTo(Manifiesto::class);
    }

    public function contenedor(): BelongsTo
    {
        return $this->belongsTo(Contenedor::class);
    }

    public function pieza(): BelongsTo
    {
        return $this->belongsTo(Pieza::class);
    }

    public function recibidoFisicoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recibido_fisico_por');
    }
}
