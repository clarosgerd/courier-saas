<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** StageBOX: embarque internacional de paquetes del warehouse hacia Bolivia. */
class BoxEmbarque extends Model
{
    protected $table = 'box_embarque';

    protected $attributes = ['estado' => 'ABIERTO'];

    protected $fillable = ['codigo', 'sucursal_origen_id', 'sucursal_destino_id', 'modalidad', 'agencia_despachante', 'documento_transporte', 'transportista',
        'dui_numero', 'costo_flete_usd', 'llegada_estimada', 'estado', 'cerrado_en', 'salida_en', 'aduana_en', 'liberado_en', 'recibido_en', 'anulado_en', 'created_by', 'recepcion_cerrada_en', 'recepcion_cerrada_por'];

    public function paquetes(): HasMany
    {
        return $this->hasMany(BoxPaquete::class, 'embarque_id');
    }
}
