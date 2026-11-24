<?php

namespace App\Actions\StageAdmin;

use App\Models\User;
use App\Models\Vehiculo;
use App\Models\VehiculoAsignacion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-06 -- asignar un mensajero a un vehículo.
 *
 * - El vehículo tiene un solo mensajero por vez: si ya tenía uno, esa asignación se cierra el día
 *   anterior (es "cambiar el mensajero" desde la ficha del vehículo).
 * - Un mensajero solo puede tener un vehículo a la vez (lo garantiza también la base): si ya
 *   tiene otro, se rechaza avisando cuál, salvo que se pida `cerrar_anterior`.
 */
class AsignarVehiculoAction
{
    public function asignar(Vehiculo $vehiculo, User $mensajero, Carbon $desde, ?Carbon $hasta, bool $cerrarAnterior, ?User $actor): VehiculoAsignacion
    {
        if ($mensajero->role !== 'mensajero' || ! $mensajero->is_active) {
            throw ValidationException::withMessages(['user_id' => 'Solo se puede asignar un mensajero activo.']);
        }
        if (! $vehiculo->activo) {
            throw ValidationException::withMessages(['vehiculo' => 'El vehículo está inactivo.']);
        }

        return DB::transaction(function () use ($vehiculo, $mensajero, $desde, $hasta, $cerrarAnterior, $actor) {
            $otro = VehiculoAsignacion::with('vehiculo:id,placa')->where('user_id', $mensajero->id)
                ->where('vehiculo_id', '<>', $vehiculo->id)->cruzaCon($desde)->lockForUpdate()->first();
            if ($otro && ! $cerrarAnterior) {
                throw ValidationException::withMessages(['user_id' => "{$mensajero->name} ya tiene asignado el vehículo {$otro->vehiculo->placa}. "
                    .'Un mensajero solo puede tener un vehículo a la vez: confirmá con "cerrar la asignación anterior".']);
            }
            if ($otro) {
                $this->cerrar($otro, $desde);
            }

            // Lo que el vehículo o el mismo mensajero tuvieran desde esa fecha en adelante termina el día anterior.
            VehiculoAsignacion::where(fn ($q) => $q->where('vehiculo_id', $vehiculo->id)->orWhere('user_id', $mensajero->id))
                ->cruzaCon($desde)->lockForUpdate()->get()
                ->each(fn (VehiculoAsignacion $a) => $this->cerrar($a, $desde));

            $asignacion = VehiculoAsignacion::create([
                'vehiculo_id' => $vehiculo->id, 'user_id' => $mensajero->id,
                'desde' => $desde->toDateString(), 'hasta' => $hasta?->toDateString(), 'asignado_por' => $actor?->id,
            ]);

            activity()->performedOn($vehiculo)->causedBy($actor)->event('asignacion')
                ->log("Asignado a {$mensajero->name} desde ".$desde->format('d/m/Y'));

            return $asignacion;
        });
    }

    /** Termina la asignación vigente del vehículo (hoy o en la fecha indicada). */
    public function liberar(Vehiculo $vehiculo, Carbon $hasta, ?User $actor): void
    {
        $abiertas = VehiculoAsignacion::where('vehiculo_id', $vehiculo->id)->abierta()->get();
        if ($abiertas->isEmpty()) {
            throw ValidationException::withMessages(['vehiculo' => 'El vehículo no tiene un mensajero asignado.']);
        }

        foreach ($abiertas as $a) {
            if ($hasta->lt($a->desde)) {
                $a->delete(); // todavía no había empezado: se anula
            } else {
                $a->update(['hasta' => $hasta->toDateString()]);
            }
        }

        activity()->performedOn($vehiculo)->causedBy($actor)->event('asignacion')->log('Sin mensajero desde '.$hasta->copy()->addDay()->format('d/m/Y'));
    }

    /**
     * Cierra una asignación el día anterior a `$desde`; si ni siquiera había empezado, se anula.
     * Nunca la alarga: solo se llama con asignaciones que siguen vigentes en `$desde` (`cruzaCon`).
     */
    private function cerrar(VehiculoAsignacion $asignacion, Carbon $desde): void
    {
        $fin = $desde->copy()->subDay();
        if ($fin->lt($asignacion->desde)) {
            $asignacion->delete();
        } elseif ($asignacion->hasta === null || $fin->lt($asignacion->hasta)) {
            $asignacion->update(['hasta' => $fin->toDateString()]);
        }
    }
}
