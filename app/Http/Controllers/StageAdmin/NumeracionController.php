<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\RangoNumeracion;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-18 Numeración (solo admin). Rangos de numeración por tipo (guía, AWB,
 * contenedor, manifiesto, despacho) y opcionalmente por sucursal; sin sucursal = global.
 * `RangoNumeracion::reservarNumero()` usa primero el rango de la sucursal y después el global,
 * salteando los agotados.
 *
 * Un rango no se borra ni se le cambia el inicio (ya pudo entregar números): se puede achicar
 * o ampliar el tope (`hasta`) y activar/desactivar. Dos rangos del mismo tipo no se pueden
 * superponer (también lo impide la base).
 *
 * Rangos de dispositivo (`dispositivo_id`): bandas para el celular de un mensajero, que numera
 * guías sin conexión (MSG-14) y las sincroniza con `POST /api/shipments` + `numero`. La numeración
 * del servidor nunca los usa.
 */
#[Group('ADM-18 Numeración', weight: 18)]
class NumeracionController extends Controller
{
    public const TIPOS = ['GUIA', 'AWB', 'CONTENEDOR', 'MANIFIESTO', 'DESPACHO', 'BOX'];

    public const UMBRAL_ALERTA_PCT = 80;

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'tipo' => ['sometimes', Rule::in(self::TIPOS)],
            'sucursal_id' => ['sometimes', 'integer'],
            'dispositivo_id' => ['sometimes', 'integer'],
            'activo' => ['sometimes', 'boolean'],
        ]);

        // Los talonarios impresos se administran en ADM-26.
        $rangos = RangoNumeracion::with(['sucursal:id,abreviatura,name', 'dispositivo.user:id,name'])->where('talonario', false)
            ->when($filtros['tipo'] ?? null, fn ($q, $tipo) => $q->where('tipo', $tipo))
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->where('sucursal_id', $id))
            ->when($filtros['dispositivo_id'] ?? null, fn ($q, $id) => $q->where('dispositivo_id', $id))
            ->when(isset($filtros['activo']), fn ($q) => $q->where('activo', $request->boolean('activo')))
            ->orderBy('tipo')->orderBy('desde')
            ->get()
            ->map(fn (RangoNumeracion $r) => $this->json($r));

        return response()->json([
            'data' => $rangos,
            'meta' => [
                'tipos' => self::TIPOS,
                'umbral_alerta_pct' => self::UMBRAL_ALERTA_PCT,
                'en_alerta' => $rangos->where('alerta', true)->count(),
            ],
        ]);
    }

    /** Asignar un rango nuevo. Arranca en `desde`. */
    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'tipo' => ['required', Rule::in(self::TIPOS)],
            'sucursal_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            // Celular de un mensajero (aprobado): numera sin conexión con esta banda. Solo guías.
            'dispositivo_id' => ['nullable', 'integer', Rule::exists('dispositivo', 'id')->where('estado', 'ACTIVO')],
            'desde' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'hasta' => ['required', 'integer', 'gte:desde', 'max:999999999999'],
        ], ['hasta.gte' => 'El "hasta" tiene que ser mayor o igual que el "desde".', 'dispositivo_id.exists' => 'El celular no existe o no está aprobado.']);
        if (! empty($datos['dispositivo_id']) && $datos['tipo'] !== 'GUIA') {
            throw ValidationException::withMessages(['tipo' => 'Un celular solo numera guías.']);
        }

        $this->exigirSinSuperposicion($datos['tipo'], (int) $datos['desde'], (int) $datos['hasta']);

        $rango = RangoNumeracion::create($datos + ['siguiente' => $datos['desde'], 'activo' => true]);
        activity()->performedOn($rango)->causedBy($request->user())->event('created')
            ->log("Rango {$rango->tipo} {$rango->desde}–{$rango->hasta} asignado");

        return response()->json(['data' => $this->json($rango->load(['sucursal:id,abreviatura,name', 'dispositivo.user:id,name']))], 201);
    }

    /** Solo `hasta` (achicar hasta lo ya usado, o ampliar sin pisar otro rango) y `activo`. */
    public function update(Request $request, RangoNumeracion $rango): JsonResponse
    {
        abort_if($rango->talonario, 404, 'Los talonarios se administran en Talonarios y agencias.');
        $datos = $request->validate([
            'hasta' => ['sometimes', 'integer', 'max:999999999999'],
            'activo' => ['sometimes', 'boolean'],
        ]);

        if (isset($datos['hasta'])) {
            $ultimoUsado = $rango->siguiente - 1;
            if ($datos['hasta'] < max($rango->desde, $ultimoUsado)) {
                throw ValidationException::withMessages(['hasta' => $ultimoUsado >= $rango->desde
                    ? "Ya se usaron números hasta el {$ultimoUsado}: el tope no puede ser menor."
                    : "El tope no puede ser menor que el inicio ({$rango->desde})."]);
            }
            $this->exigirSinSuperposicion($rango->tipo, $rango->desde, (int) $datos['hasta'], $rango->id);
        }

        $rango->update($datos);
        activity()->performedOn($rango)->causedBy($request->user())->event('updated')
            ->log("Rango {$rango->tipo} {$rango->desde}–{$rango->hasta}".($rango->activo ? '' : ' (inactivo)'));

        return response()->json(['data' => $this->json($rango->fresh()->load(['sucursal:id,abreviatura,name', 'dispositivo.user:id,name']))]);
    }

    private function exigirSinSuperposicion(string $tipo, int $desde, int $hasta, ?int $ignorarId = null): void
    {
        $choca = RangoNumeracion::where('tipo', $tipo)->where('talonario', false)
            ->when($ignorarId, fn ($q) => $q->whereKeyNot($ignorarId))
            ->where('desde', '<=', $hasta)->where('hasta', '>=', $desde)
            ->orderBy('desde')->first();

        if ($choca) {
            throw ValidationException::withMessages(['desde' => "Se superpone con el rango {$tipo} {$choca->desde}–{$choca->hasta}"
                .($choca->sucursal_id ? '' : ' (global)').'. Elegí otra banda o achicá ese rango.']);
        }
    }

    private function json(RangoNumeracion $r): array
    {
        $consumido = $r->consumidoPct();

        return [
            'id' => $r->id,
            'tipo' => $r->tipo,
            'sucursal' => $r->sucursal ? ['id' => $r->sucursal->id, 'abreviatura' => $r->sucursal->abreviatura, 'nombre' => $r->sucursal->name] : null,
            'dispositivo' => $r->dispositivo ? ['id' => $r->dispositivo->id, 'modelo' => $r->dispositivo->modelo, 'estado' => $r->dispositivo->estado, 'usuario' => $r->dispositivo->user?->name] : null,
            'desde' => $r->desde,
            'hasta' => $r->hasta,
            'siguiente' => $r->siguiente,
            'disponibles' => $r->disponibles(),
            'consumido_pct' => $consumido,
            'agotado' => $r->disponibles() === 0,
            'alerta' => $r->activo && $r->disponibles() > 0 && $consumido >= self::UMBRAL_ALERTA_PCT,
            'activo' => $r->activo,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }
}
