<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InspeccionSeguridad extends Model
{
    protected $table = 'inspeccion_seguridad';

    // Sin created_at/updated_at reales -- usa inspeccionada_en (mismo bug ya
    // conocido de EventoTracking/MensajeEntrante/Excepcion/AjusteGuia/Custodia).
    public $timestamps = false;

    protected $fillable = ['guia_id', 'contenedor_id', 'metodo', 'resultado', 'inspector_id', 'observaciones', 'inspeccionada_en'];

    protected function casts(): array
    {
        return ['inspeccionada_en' => 'datetime'];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function contenedor(): BelongsTo
    {
        return $this->belongsTo(Contenedor::class);
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspector_id');
    }
}
