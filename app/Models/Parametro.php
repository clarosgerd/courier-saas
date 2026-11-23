<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/** Parámetro clave/valor de la empresa (BD del tenant). Claves válidas y defaults: `App\Support\ParametrosEmpresa`. */
class Parametro extends Model
{
    use LogsActivity;

    protected $table = 'parametro';

    protected $primaryKey = 'clave';

    protected $keyType = 'string';

    public $incrementing = false;

    const CREATED_AT = null;

    protected $fillable = ['clave', 'valor'];

    protected function casts(): array
    {
        return ['valor' => 'json'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['valor'])->logOnlyDirty()->dontLogEmptyChanges();
    }
}
