<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    protected $fillable = ['name', 'city', 'address', 'location'];

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }
}
