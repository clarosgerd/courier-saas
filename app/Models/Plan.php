<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    protected $fillable = ['name', 'monthly_price', 'included_shipments', 'extra_shipment_price', 'features'];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'extra_shipment_price' => 'decimal:2',
            'features' => 'array',
        ];
    }
}
