<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CuentaCorrienteMov extends Model
{
    protected $table = 'cuenta_corriente_mov';

    public $timestamps = false;

    protected $fillable = ['cliente_id', 'tipo', 'guia_id', 'pago_id', 'factura_id', 'importe', 'vence_en', 'descripcion', 'fecha', 'created_by'];

    protected function casts(): array
    {
        return ['importe' => 'decimal:2', 'vence_en' => 'date', 'fecha' => 'datetime'];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }

    public function factura(): BelongsTo
    {
        return $this->belongsTo(Factura::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
