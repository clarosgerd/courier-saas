<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** T62 -- resultado de una carga masiva CSV de guías de un comercio. */
class BulkUploadLog extends Model
{
    protected $fillable = ['merchant_id', 'filename', 'total_rows', 'success_count', 'errors'];

    protected function casts(): array
    {
        return [
            'errors' => 'array',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merchant_id');
    }
}
