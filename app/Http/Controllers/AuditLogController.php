<?php

namespace App\Http\Controllers;

use App\Models\Guia;
use App\Models\Rate;
use App\Models\Settlement;
use App\Models\Shipment;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

/**
 * T23 del plan: "Creación o modificación de precios por zona, peso o tarifas
 * especiales... Tarifa anterior vs. nueva (prevención de fraude interno)" --
 * exclusivo admin (el charter dice admin/supervisor; no existe rol
 * "supervisor" en nuestro modelo de 5 roles, ver T16, asi que queda solo
 * admin). Lee lo que T07 ya viene registrando en activity_log. `shipment`
 * sigue en el mapa (fase 2b) para poder auditar el histórico congelado;
 * `guia` es el equivalente activo desde la fase 2.
 */
class AuditLogController extends Controller
{
    private const ENTIDADES = [
        'guia' => Guia::class,
        'shipment' => Shipment::class,
        'settlement' => Settlement::class,
        'rate' => Rate::class,
        'user' => User::class,
    ];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entidad' => ['nullable', 'in:guia,shipment,settlement,rate,user'],
            'causer_id' => ['nullable', 'integer'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $logs = Activity::query()
            ->with('causer:id,name')
            ->when($data['entidad'] ?? null, fn ($q, $entidad) => $q->where('subject_type', self::ENTIDADES[$entidad]))
            ->when($data['causer_id'] ?? null, fn ($q, $causerId) => $q->where('causer_id', $causerId))
            ->when($data['desde'] ?? null, fn ($q, $desde) => $q->where('created_at', '>=', Calendario::inicioDelDia($desde)))
            ->when($data['hasta'] ?? null, fn ($q, $hasta) => $q->where('created_at', '<', Calendario::inicioDelDia(Carbon::parse($hasta)->addDay())))
            ->latest()
            ->paginate($data['per_page'] ?? 25);

        $logs->getCollection()->transform(fn (Activity $log) => [
            'id' => $log->id,
            'entidad' => array_search($log->subject_type, self::ENTIDADES, true) ?: $log->subject_type,
            'subject_id' => $log->subject_id,
            'event' => $log->event,
            'cambios' => $log->attribute_changes,
            'causer' => $log->causer?->only(['id', 'name']),
            'created_at' => $log->created_at,
        ]);

        return response()->json($logs);
    }
}
