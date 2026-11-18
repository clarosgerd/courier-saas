<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Esquema para T25 (facturación SIN) -- bloqueado hoy, nada crea filas acá todavía. */
class Invoice extends Model
{
    protected $attributes = [
        'sin_status' => 'pending',
    ];

    protected $fillable = [
        'shipment_id', 'settlement_id', 'cuf', 'invoice_number',
        'nit_ci', 'amount', 'xml_url', 'pdf_url', 'sin_status',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class);
    }
}
