<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** StageCLI · CLI-13: una carga masiva desde Excel (ver `App\Support\Cli\CargaMasivaCliente`). */
class CargaMasiva extends Model
{
    protected $table = 'carga_masiva';

    protected $fillable = [
        'cliente_id', 'cliente_usuario_id', 'archivo', 'estado', 'direccion_recojo_id', 'sucursal_origen_id', 'servicio_id',
        'confirmacion', 'total_filas', 'creadas', 'fallidas', 'etiquetas_path', 'confirmada_en', 'terminada_en',
    ];

    protected function casts(): array
    {
        return ['confirmacion' => 'array'];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function clienteUsuario(): BelongsTo
    {
        return $this->belongsTo(ClienteUsuario::class);
    }

    public function direccionRecojo(): BelongsTo
    {
        return $this->belongsTo(Direccion::class, 'direccion_recojo_id');
    }

    public function sucursalOrigen(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_origen_id');
    }

    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Servicio::class);
    }

    public function filas(): HasMany
    {
        return $this->hasMany(CargaMasivaFila::class, 'carga_id');
    }
}
