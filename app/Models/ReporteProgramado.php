<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** ADM-17 -- reporte que se manda solo por correo (ver migración `create_reporte_programado_table`). */
class ReporteProgramado extends Model
{
    protected $table = 'reporte_programado';

    protected $attributes = ['formato' => 'xlsx', 'activo' => true];

    protected $fillable = ['reporte', 'filtros', 'formato', 'frecuencia', 'dia', 'destinatarios', 'activo', 'ultimo_envio_en', 'ultimo_error', 'created_by'];

    protected function casts(): array
    {
        return ['filtros' => 'array', 'destinatarios' => 'array', 'activo' => 'boolean', 'dia' => 'integer', 'ultimo_envio_en' => 'datetime'];
    }

    /** ¿Le toca enviarse en `$hoy` (y todavía no se envió hoy)? */
    public function corresponde(Carbon $hoy): bool
    {
        if (! $this->activo || ($this->ultimo_envio_en && $this->ultimo_envio_en->copy()->setTimezone(config('app.timezone'))->isSameDay($hoy))) {
            return false;
        }

        return match ($this->frecuencia) {
            'DIARIA' => true,
            'SEMANAL' => $hoy->dayOfWeekIso === $this->dia,
            'MENSUAL' => $hoy->day === $this->dia,
        };
    }

    /** @return array{desde: string, hasta: string} el período cerrado anterior a `$hoy` según la frecuencia */
    public function periodo(Carbon $hoy): array
    {
        [$desde, $hasta] = match ($this->frecuencia) {
            'DIARIA' => [$hoy->copy()->subDay(), $hoy->copy()->subDay()],
            'SEMANAL' => [$hoy->copy()->subWeek()->startOfWeek(), $hoy->copy()->subWeek()->endOfWeek()],
            'MENSUAL' => [$hoy->copy()->subMonthNoOverflow()->startOfMonth(), $hoy->copy()->subMonthNoOverflow()->endOfMonth()],
        };

        return ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()];
    }
}
