<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * StageCLI · código de acceso por WhatsApp (ingreso o registro). Ver `App\Support\Cli\CodigoAcceso`.
 *
 * @property int $id
 * @property string $solicitud
 * @property string $proposito
 * @property string $celular
 * @property int|null $cliente_usuario_id
 * @property array<string, mixed>|null $datos
 * @property string $codigo_hash
 * @property int $intentos
 * @property Carbon $expira_en
 * @property Carbon|null $bloqueado_hasta
 * @property Carbon|null $usado_en
 */
class OtpCodigo extends Model
{
    protected $table = 'otp_codigo';

    public const UPDATED_AT = null;

    protected $fillable = [
        'solicitud', 'proposito', 'celular', 'cliente_usuario_id', 'datos', 'codigo_hash',
        'intentos', 'expira_en', 'bloqueado_hasta', 'usado_en',
    ];

    protected $hidden = ['codigo_hash', 'datos'];

    protected function casts(): array
    {
        return [
            'datos' => 'array',
            'intentos' => 'integer',
            'expira_en' => 'datetime',
            'bloqueado_hasta' => 'datetime',
            'usado_en' => 'datetime',
        ];
    }

    public function clienteUsuario(): BelongsTo
    {
        return $this->belongsTo(ClienteUsuario::class);
    }
}
