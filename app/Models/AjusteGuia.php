<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AjusteGuia extends Model
{
    protected $table = 'ajuste_guia';

    // Sin created_at/updated_at reales -- usa registrado_en (mismo bug ya
    // conocido de EventoTracking/MensajeEntrante/Excepcion).
    public $timestamps = false;

    protected $attributes = ['estado' => 'REGISTRADO'];

    protected $fillable = [
        'guia_id', 'pieza_id', 'tipo', 'valor_anterior', 'valor_nuevo', 'diferencia_importe',
        'foto_url', 'factura_id', 'estado', 'registrado_por', 'registrado_en',
    ];

    protected function casts(): array
    {
        return [
            'valor_anterior' => 'array', 'valor_nuevo' => 'array', 'diferencia_importe' => 'decimal:2',
            'registrado_en' => 'datetime',
        ];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function pieza(): BelongsTo
    {
        return $this->belongsTo(Pieza::class);
    }

    public function factura(): BelongsTo
    {
        return $this->belongsTo(Factura::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }
}
