<?php

namespace App\Support\Calendario;

use App\Models\Ciudad;
use App\Models\Servicio;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Días hábiles de la empresa: no son hábiles los domingos ni los feriados (nacionales, o del
 * departamento de la ciudad que se indique). Hora de Bolivia.
 */
class Calendario
{
    public const ZONA = 'America/La_Paz';

    /**
     * Un instante guardado en UTC como hora de Bolivia, 'Y-m-d H:i', para mandarlo a las apps sin
     * zona (convención: un texto sin zona es hora de La Paz). No va para horas de pared (ventanas de
     * recojo, salida de un despacho, fecha estimada), que ya se guardan con los dígitos de La Paz.
     */
    public static function local(\DateTimeInterface|string $instante, string $formato = 'Y-m-d H:i'): string
    {
        return Carbon::parse($instante instanceof \DateTimeInterface ? $instante : (string) $instante, 'UTC')->setTimezone(self::ZONA)->format($formato);
    }

    /**
     * La fecha de hoy en Bolivia, 'Y-m-d'. `today()` de Laravel es la fecha UTC: de 20:00 a 24:00
     * en La Paz ya da el día siguiente. Para vencimientos, plazos, vigencias y cortes.
     */
    public static function hoy(): string
    {
        return now(self::ZONA)->toDateString();
    }

    /**
     * Hoy en Bolivia como Carbon a las 00:00, para cuentas de días (`addDays`, `diffInDays`,
     * `subYear`). Lleva la zona de la aplicación: solo cuenta la fecha.
     */
    public static function dia(): Carbon
    {
        return Carbon::parse(self::hoy());
    }

    /**
     * El instante (UTC) en que empieza un día de Bolivia, para comparar contra columnas de instante
     * (`realizado_en >= ...`). Sin fecha, hoy.
     */
    public static function inicioDelDia(Carbon|string|null $fecha = null): Carbon
    {
        $fecha = $fecha instanceof Carbon ? $fecha->toDateString() : ($fecha ?? self::hoy());

        return Carbon::parse(substr((string) $fecha, 0, 10), self::ZONA)->startOfDay()->utc();
    }

    /** El instante (UTC) en que empieza el mes en curso en Bolivia. */
    public static function inicioDelMes(): Carbon
    {
        return now(self::ZONA)->startOfMonth()->utc();
    }

    /**
     * SQL: la fecha de Bolivia de una columna de instante, sea `timestamp` (dígitos UTC) o
     * `timestamptz` (la sesión de Postgres está en UTC, config/database.php).
     */
    public static function diaSql(string $columna): string
    {
        return "(({$columna})::timestamptz AT TIME ZONE '".self::ZONA."')::date";
    }

    /** Como `local()`, para un instante que puede faltar. */
    public static function localONull(mixed $instante, string $formato = 'Y-m-d H:i'): ?string
    {
        return $instante === null || $instante === '' ? null : self::local($instante, $formato);
    }

    /** @var array<string, array<string, true>> feriados ya leídos, por departamento ('' = solo nacionales) */
    private array $cache = [];

    public function esHabil(Carbon|string $dia, ?int $ciudadId = null): bool
    {
        $dia = $dia instanceof Carbon ? $dia : Carbon::parse($dia);

        return ! $dia->isSunday() && ! $this->esFeriado($dia, $ciudadId);
    }

    public function esFeriado(Carbon|string $dia, ?int $ciudadId = null): bool
    {
        $fecha = ($dia instanceof Carbon ? $dia : Carbon::parse($dia))->toDateString();

        return isset($this->feriados($this->departamento($ciudadId))[$fecha]);
    }

    /** El mismo día si es hábil; si no, el próximo hábil. */
    public function proximoHabil(Carbon $dia, ?int $ciudadId = null): Carbon
    {
        $dia = $dia->copy();
        for ($i = 0; $i < 60 && ! $this->esHabil($dia, $ciudadId); $i++) {
            $dia->addDay();
        }

        return $dia;
    }

    /**
     * Fecha estimada de llegada de un servicio con horas de compromiso: desde ahora (o desde mañana a
     * las 8:00 si ya pasó la hora de corte de recojos), más las horas; si cae en un día no hábil de la
     * ciudad de destino, el próximo hábil.
     */
    public function fechaEstimada(?Servicio $s, ?int $ciudadDestinoId = null): ?string
    {
        if (! $s?->horas_compromiso) {
            return null;
        }
        $ahora = Carbon::parse(now()->setTimezone(self::ZONA)->format('Y-m-d H:i:s'));
        $corte = (string) ParametrosEmpresa::valor('operacion', 'hora_corte_recojos');
        $desde = $ahora->format('H:i') > $corte ? $ahora->copy()->addDay()->setTime(8, 0) : $ahora;

        return $this->proximoHabil($desde->copy()->addHours((int) $s->horas_compromiso), $ciudadDestinoId)->toDateString();
    }

    private function departamento(?int $ciudadId): string
    {
        return $ciudadId ? (string) Ciudad::whereKey($ciudadId)->value('departamento') : '';
    }

    /** @return array<string, true> */
    private function feriados(string $departamento): array
    {
        return $this->cache[$departamento] ??= DB::table('feriado')
            ->where(fn ($q) => $q->whereNull('departamento')->when($departamento !== '', fn ($w) => $w->orWhere('departamento', $departamento)))
            ->pluck('fecha')->mapWithKeys(fn ($f) => [substr((string) $f, 0, 10) => true])->all();
    }
}
