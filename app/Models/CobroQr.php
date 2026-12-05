<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un QR de cobro (StageCLI): de una guía (CLI-08) o del saldo de la cuenta corriente (CLI-15).
 * Ver `App\Support\Pagos\CobrosQr`.
 *
 * @property int $id
 * @property string $codigo
 * @property int $cliente_id
 * @property string|null $guia_id
 * @property string $concepto
 * @property string $monto
 * @property string $estado
 * @property string $proveedor
 * @property string|null $referencia_proveedor
 * @property string $qr
 * @property Carbon $vence_en
 * @property Carbon|null $pagado_en
 * @property int|null $pago_id
 */
class CobroQr extends Model
{
    protected $table = 'cobro_qr';

    protected $fillable = [
        'codigo', 'cliente_id', 'guia_id', 'concepto', 'monto', 'estado', 'proveedor', 'referencia_proveedor',
        'qr', 'vence_en', 'pagado_en', 'pago_id', 'cliente_usuario_id', 'cobrado_por', 'jornada_id', 'carga_masiva_id',
        'solicitud_cambio_id',
    ];

    protected function casts(): array
    {
        return ['monto' => 'decimal:2', 'vence_en' => 'datetime', 'pagado_en' => 'datetime'];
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

    /** Concepto CAMBIO: el recargo de un cambio de lugar que paga el destinatario (DST-07). */
    public function solicitudCambio(): BelongsTo
    {
        return $this->belongsTo(SolicitudCambioEntrega::class, 'solicitud_cambio_id');
    }
}
