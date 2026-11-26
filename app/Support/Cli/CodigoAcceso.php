<?php

namespace App\Support\Cli;

use App\Models\OtpCodigo;
use App\Support\WhatsApp\MetaWhatsAppSender;
use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * StageCLI · CLI-01/02 -- códigos de acceso por WhatsApp. 6 dígitos, valen 5 minutos, se pueden
 * reenviar a los 45 segundos; 3 intentos fallidos bloquean ese celular 15 minutos.
 *
 * Fechas: se comparan como hora de pared (`Y-m-d H:i:s`), igual que el resto de la app.
 */
class CodigoAcceso
{
    public const VIGENCIA_MIN = 5;

    public const REENVIO_SEG = 45;

    public const INTENTOS = 3;

    public const BLOQUEO_MIN = 15;

    public function __construct(private WhatsAppSender $whatsapp) {}

    public static function normalizar(string $celular): string
    {
        return MetaWhatsAppSender::normalizarCelular($celular);
    }

    /** `+591 7•••• 4521` */
    public static function enmascarar(string $celular): string
    {
        $d = self::normalizar($celular);
        $local = substr($d, 3);

        return '+591 '.substr($local, 0, 1).str_repeat('•', max(0, strlen($local) - 5)).' '.substr($local, -4);
    }

    /** Hasta cuándo está bloqueado ese celular (null = no lo está). */
    public function bloqueadoHasta(string $celular): ?string
    {
        $hasta = OtpCodigo::where('celular', self::normalizar($celular))->whereNotNull('bloqueado_hasta')
            ->latest('id')->value('bloqueado_hasta');
        $hasta = $hasta ? self::pared($hasta) : null;

        return $hasta && $hasta > now()->format('Y-m-d H:i:s') ? $hasta : null;
    }

    /** Segundos que faltan para poder pedir otro código a ese celular (0 = ya puede). */
    public function esperaReenvio(string $celular): int
    {
        $ultimo = OtpCodigo::where('celular', self::normalizar($celular))->latest('id')->value('created_at');
        if (! $ultimo) {
            return 0;
        }
        $puede = Carbon::parse(self::pared($ultimo))->addSeconds(self::REENVIO_SEG);

        return max(0, (int) ceil(Carbon::parse(now()->format('Y-m-d H:i:s'))->diffInSeconds($puede, false)));
    }

    /** Crea el código y lo manda por WhatsApp. */
    public function emitir(string $proposito, string $celular, ?int $clienteUsuarioId = null, ?array $datos = null): OtpCodigo
    {
        $codigo = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otp = OtpCodigo::create([
            'solicitud' => (string) Str::uuid(),
            'proposito' => $proposito,
            'celular' => self::normalizar($celular),
            'cliente_usuario_id' => $clienteUsuarioId,
            'datos' => $datos,
            'codigo_hash' => Hash::make($codigo),
            'expira_en' => now()->addMinutes(self::VIGENCIA_MIN)->format('Y-m-d H:i:s'),
        ]);
        $this->whatsapp->enviarPlantilla($celular, (string) config('services.whatsapp.plantilla_codigo_acceso'), [$codigo]);

        return $otp;
    }

    /**
     * Verifica el código de una solicitud. Devuelve el OTP (ya marcado como usado) o el motivo:
     * INVALIDO (no existe, ya se usó o es de otro propósito), VENCIDO, BLOQUEADO o INCORRECTO
     * (con los intentos que quedan).
     *
     * @return array{0: OtpCodigo|null, 1: string|null, 2: int}
     */
    public function verificar(string $solicitud, string $codigo, string $proposito): array
    {
        $otp = Str::isUuid($solicitud) ? OtpCodigo::where('solicitud', $solicitud)->where('proposito', $proposito)->first() : null;
        if (! $otp || $otp->usado_en) {
            return [null, 'INVALIDO', 0];
        }
        if ($this->bloqueadoHasta($otp->celular)) {
            return [null, 'BLOQUEADO', 0];
        }
        if (self::pared($otp->getRawOriginal('expira_en')) <= now()->format('Y-m-d H:i:s')) {
            return [null, 'VENCIDO', 0];
        }
        if (! Hash::check($codigo, $otp->codigo_hash)) {
            $otp->intentos++;
            if ($otp->intentos >= self::INTENTOS) {
                $otp->bloqueado_hasta = now()->addMinutes(self::BLOQUEO_MIN)->format('Y-m-d H:i:s');
            }
            $otp->save();

            return [null, $otp->intentos >= self::INTENTOS ? 'BLOQUEADO' : 'INCORRECTO', self::INTENTOS - $otp->intentos];
        }

        $otp->update(['usado_en' => now()->format('Y-m-d H:i:s')]);

        return [$otp, null, 0];
    }

    /** Valor de una columna timestamptz como hora de pared, sin convertir zonas. */
    private static function pared(mixed $valor): string
    {
        return substr((string) ($valor instanceof \DateTimeInterface ? $valor->format('Y-m-d H:i:s') : $valor), 0, 19);
    }
}
