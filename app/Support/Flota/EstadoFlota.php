<?php

namespace App\Support\Flota;

use App\Models\DocumentoVehiculo;
use App\Models\InspeccionVehiculo;
use App\Models\Jornada;
use App\Models\MantenimientoVehiculo;
use App\Models\Vehiculo;
use App\Support\Calendario\Calendario;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Collection;

/**
 * ADM-06 F2 -- estado de la flota: checklist de inspección, estado de cada vehículo (operativo / no
 * apto / inactivo), próximo mantenimiento y alertas (documentos vencidos o por vencer,
 * mantenimientos que tocan, vehículos no aptos).
 */
class EstadoFlota
{
    /** Ítems del checklist diario (MSG-02). */
    public const CHECKLIST = [
        'luces' => 'Luces',
        'frenos' => 'Frenos',
        'llantas' => 'Llantas',
        'documentos' => 'Documentos del vehículo',
        'casco' => 'Casco / equipo de seguridad',
        'caja_carga' => 'Caja de carga',
    ];

    /** Km actual: el mayor registrado en jornadas o mantenimientos. */
    public static function kmActual(Vehiculo $v): ?int
    {
        $km = max(
            (int) Jornada::where('vehiculo_id', $v->id)->max('km_fin'),
            (int) Jornada::where('vehiculo_id', $v->id)->max('km_inicio'),
            (int) MantenimientoVehiculo::where('vehiculo_id', $v->id)->max('km'),
        );

        return $km > 0 ? $km : null;
    }

    /**
     * NO_APTO si la última inspección lo marcó no apto y después no hubo un mantenimiento correctivo
     * ni una inspección apta; INACTIVO si está desactivado.
     *
     * @return array{estado: string, motivo: ?string}
     */
    public static function estado(Vehiculo $v): array
    {
        if (! $v->activo) {
            return ['estado' => 'INACTIVO', 'motivo' => null];
        }
        $ultima = InspeccionVehiculo::where('vehiculo_id', $v->id)->latest('realizada_en')->latest('id')->first();
        if ($ultima && ! $ultima->apto) {
            $reparado = MantenimientoVehiculo::where('vehiculo_id', $v->id)->where('tipo', 'CORRECTIVO')
                ->where('fecha', '>=', $ultima->realizada_en->toDateString())->where('created_at', '>=', $ultima->realizada_en)->exists();
            if (! $reparado) {
                return ['estado' => 'NO_APTO', 'motivo' => 'Inspección con fallas: '.implode(', ', array_map(fn ($f) => self::CHECKLIST[$f] ?? $f, $ultima->fallas()))];
            }
        }

        return ['estado' => 'OPERATIVO', 'motivo' => null];
    }

    /** @return array{fecha: ?string, km: ?int, faltan_km: ?int, faltan_dias: ?int}|null el próximo según el último mantenimiento que lo fijó */
    public static function proximoMantenimiento(Vehiculo $v, ?int $kmActual): ?array
    {
        $m = MantenimientoVehiculo::where('vehiculo_id', $v->id)
            ->where(fn ($q) => $q->whereNotNull('proximo_km')->orWhereNotNull('proxima_fecha'))
            ->orderByDesc('fecha')->orderByDesc('id')->first();
        if (! $m) {
            return null;
        }

        return [
            'fecha' => $m->proxima_fecha?->toDateString(),
            'km' => $m->proximo_km,
            'faltan_km' => $m->proximo_km !== null && $kmActual !== null ? $m->proximo_km - $kmActual : null,
            'faltan_dias' => $m->proxima_fecha ? (int) Calendario::dia()->diffInDays($m->proxima_fecha, false) : null,
        ];
    }

    /**
     * Alertas de la flota (o de un vehículo).
     *
     * @return Collection<int, array{tipo: string, nivel: string, vehiculo: array, detalle: string, fecha?: ?string}>
     */
    public static function alertas(?int $vehiculoId = null): Collection
    {
        $dias = (int) ParametrosEmpresa::valor('flota', 'dias_aviso_documentos');
        $kmAviso = (int) ParametrosEmpresa::valor('flota', 'km_aviso_mantenimiento');
        $vehiculos = Vehiculo::where('activo', true)->when($vehiculoId, fn ($q, $id) => $q->whereKey($id))->get()->keyBy('id');
        $ref = fn (Vehiculo $v) => ['id' => $v->id, 'placa' => $v->placa];
        $alertas = collect();

        // Documentos: el vigente de cada tipo (el de vencimiento más lejano) vencido o por vencer.
        DocumentoVehiculo::whereIn('vehiculo_id', $vehiculos->keys())->get()
            ->groupBy(fn ($d) => $d->vehiculo_id.'|'.$d->tipo)->map(fn ($g) => $g->sortByDesc('vence_en')->first())
            ->filter(fn ($d) => $d->vence_en->lte(Calendario::dia()->addDays($dias)))
            ->each(function ($d) use ($alertas, $vehiculos, $ref) {
                $faltan = (int) Calendario::dia()->diffInDays($d->vence_en, false);
                $alertas->push([
                    'tipo' => 'DOCUMENTO', 'nivel' => $faltan < 0 ? 'ALTA' : ($faltan <= 7 ? 'MEDIA' : 'BAJA'),
                    'vehiculo' => $ref($vehiculos[$d->vehiculo_id]), 'fecha' => $d->vence_en->toDateString(),
                    'detalle' => str_replace('_', ' ', $d->tipo).($faltan < 0 ? ' vencido hace '.abs($faltan).' día(s)' : ($faltan === 0 ? ' vence hoy' : " vence en {$faltan} día(s)")),
                ]);
            });

        foreach ($vehiculos as $v) {
            $km = self::kmActual($v);
            if ($p = self::proximoMantenimiento($v, $km)) {
                $porKm = $p['faltan_km'] !== null && $p['faltan_km'] <= $kmAviso;
                $porFecha = $p['faltan_dias'] !== null && $p['faltan_dias'] <= $dias;
                if ($porKm || $porFecha) {
                    $vencido = ($p['faltan_km'] !== null && $p['faltan_km'] <= 0) || ($p['faltan_dias'] !== null && $p['faltan_dias'] < 0);
                    $alertas->push([
                        'tipo' => 'MANTENIMIENTO', 'nivel' => $vencido ? 'ALTA' : 'MEDIA', 'vehiculo' => $ref($v), 'fecha' => $p['fecha'],
                        'detalle' => 'Mantenimiento '.($vencido ? 'vencido' : 'próximo').': '.implode(' / ', array_filter([
                            $p['km'] !== null ? "a los {$p['km']} km".($km !== null ? " (va en {$km})" : '') : null,
                            $p['fecha'] ? "el {$p['fecha']}" : null,
                        ])),
                    ]);
                }
            }
            $estado = self::estado($v);
            if ($estado['estado'] === 'NO_APTO') {
                $alertas->push(['tipo' => 'INSPECCION', 'nivel' => 'ALTA', 'vehiculo' => $ref($v), 'fecha' => null, 'detalle' => $estado['motivo']]);
            }
        }

        $orden = ['ALTA' => 0, 'MEDIA' => 1, 'BAJA' => 2];

        return $alertas->sortBy(fn ($a) => $orden[$a['nivel']].($a['fecha'] ?? '9999'))->values();
    }
}
