<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADM-04 -- celular de un mensajero: PENDIENTE (espera aprobación), ACTIVO o REVOCADO. */
class Dispositivo extends Model
{
    protected $table = 'dispositivo';

    public $timestamps = false;

    protected $attributes = ['estado' => 'PENDIENTE'];

    protected $fillable = [
        'user_id', 'identificador', 'modelo', 'plataforma', 'version_app', 'token_push', 'estado', 'registrado_en',
        'aprobado_por', 'aprobado_en', 'revocado_por', 'revocado_en', 'motivo_revocacion', 'ultima_sincronizacion_en',
    ];

    protected $hidden = ['token_push'];

    protected function casts(): array
    {
        return [
            'registrado_en' => 'datetime', 'aprobado_en' => 'datetime', 'revocado_en' => 'datetime', 'ultima_sincronizacion_en' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function aprobadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_por');
    }

    public function revocadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revocado_por');
    }

    /** Nombre de los tokens de API emitidos para este celular (para cerrarlos al revocarlo). */
    public static function nombreToken(string $identificador): string
    {
        return 'dispositivo:'.$identificador;
    }
}
