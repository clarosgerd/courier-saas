<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/** ADM-04 -- rol de la empresa (ver migración `create_roles_permisos_y_dispositivos`). */
class Rol extends Model
{
    use LogsActivity;

    protected $table = 'rol';

    protected $attributes = ['es_sistema' => false];

    protected $fillable = ['codigo', 'nombre', 'descripcion', 'es_sistema'];

    protected function casts(): array
    {
        return ['es_sistema' => 'boolean'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['nombre', 'descripcion'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    public function usuarios(): HasMany
    {
        return $this->hasMany(User::class, 'role', 'codigo');
    }

    /** @return list<string> */
    public function permisos(): array
    {
        return DB::table('rol_permiso')->where('rol_id', $this->id)->orderBy('permiso')->pluck('permiso')->all();
    }

    /** @param  list<string>  $permisos */
    public function sincronizarPermisos(array $permisos): void
    {
        DB::transaction(function () use ($permisos) {
            DB::table('rol_permiso')->where('rol_id', $this->id)->delete();
            DB::table('rol_permiso')->insert(array_map(fn ($p) => ['rol_id' => $this->id, 'permiso' => $p], array_values(array_unique($permisos))));
        });
    }
}
