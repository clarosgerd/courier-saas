<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class EnlaceDestinatario extends Model
{
    protected $table = 'enlace_destinatario';

    public const UPDATED_AT = null;

    protected $attributes = ['usos' => 0, 'revocado' => false];

    protected $fillable = ['guia_id', 'token_hash', 'celular', 'expira_en', 'usos', 'ultimo_uso', 'revocado', 'verificado_hasta'];

    protected function casts(): array
    {
        return ['expira_en' => 'datetime', 'ultimo_uso' => 'datetime', 'revocado' => 'boolean', 'verificado_hasta' => 'datetime'];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    /**
     * Genera un enlace real para la guía (token en claro para el link de
     * WhatsApp, solo el hash SHA-256 se guarda -- igual criterio que
     * `IdempotencyKey`/`webhook_token`: nunca se persiste el secreto en claro.
     */
    public static function generarPara(Guia $guia, string $celular, int $horasValidez = 48): array
    {
        $token = Str::random(40);

        $enlace = static::create([
            'guia_id' => $guia->id,
            'token_hash' => hash('sha256', $token),
            'celular' => $celular,
            'expira_en' => now()->addHours($horasValidez),
        ]);

        return [$enlace, $token];
    }

    /** DST-03: el destinatario confirmó con el código (hora de pared, como el resto de la app). */
    public function verificado(): bool
    {
        $hasta = $this->getRawOriginal('verificado_hasta');

        return $hasta !== null && substr((string) $hasta, 0, 19) > now()->format('Y-m-d H:i:s');
    }

    /** Cada resolución exitosa cuenta como un uso -- `usos`/`ultimo_uso` existían desde la fase 8 sin que nada los escribiera. */
    public static function resolverToken(string $token): ?self
    {
        $enlace = static::where('token_hash', hash('sha256', $token))
            ->where('revocado', false)
            ->where('expira_en', '>=', now())
            ->first();

        $enlace?->increment('usos', 1, ['ultimo_uso' => now()]);

        return $enlace;
    }
}
