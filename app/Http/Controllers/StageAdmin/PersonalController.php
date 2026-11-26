<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Arqueo;
use App\Models\Calificacion;
use App\Models\Jornada;
use App\Models\Tarea;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Models\VehiculoAsignacion;
use App\Support\Permisos\CatalogoPermisos;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-05 Personal y mensajeros (solo admin). El personal son los usuarios de la
 * empresa (alta e invitación en ADM-04 Usuarios); acá se ven y se editan los datos laborales,
 * y la ficha junta vehículo, jornadas y calificaciones.
 *
 * Puntaje = promedio de estrellas de sus calificaciones. Zonas habituales: `zona_ids` (zonas de reparto).
 */
#[Group('ADM-05 Personal y mensajeros', weight: 5)]
class PersonalController extends Controller
{
    public const ESTADOS = ['ACTIVO', 'VACACION', 'BAJA', 'SUSPENDIDO'];

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'role' => ['sometimes', 'string', 'max:30'],
            'estado_personal' => ['sometimes', Rule::in(self::ESTADOS)],
            'sucursal_id' => ['sometimes', 'integer'],
            'q' => ['sometimes', 'string', 'max:100'],
        ]);

        $personal = $this->consulta()
            ->when($filtros['role'] ?? null, fn ($q, $rol) => $q->conRol($rol))
            ->when($filtros['estado_personal'] ?? null, fn ($q, $estado) => $q->where('estado_personal', $estado))
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->where(fn ($w) => $w
                ->whereHas('sucursales', fn ($s) => $s->whereKey($id))->orWhereDoesntHave('sucursales')))
            ->when($filtros['q'] ?? null, fn ($q, $texto) => $q->where(fn ($w) => $w->where('name', 'ilike', "%{$texto}%")
                ->orWhere('codigo_interno', 'ilike', "%{$texto}%")->orWhere('nro_documento', 'ilike', "%{$texto}%")))
            ->orderByRaw("estado_personal = 'BAJA'")->orderBy('name')
            ->paginate(50);

        return response()->json([
            'data' => collect($personal->items())->map(fn (User $u) => $this->json($u)),
            'meta' => [
                'current_page' => $personal->currentPage(), 'last_page' => $personal->lastPage(), 'total' => $personal->total(),
                'estados' => self::ESTADOS,
                'tipos_documento' => TipoDocumento::orderBy('codigo')->get(['codigo', 'descripcion']),
            ],
        ]);
    }

    /** Ficha: datos + vehículo (con historial) + últimas jornadas + calificaciones. */
    public function show(int $persona): JsonResponse
    {
        $user = $this->consulta()->findOrFail($persona);

        $jornadas = Jornada::with('vehiculo:id,placa')->where('user_id', $user->id)->orderByDesc('fecha')->limit(30)->get();
        $entregas = Tarea::join('ruta', 'ruta.id', '=', 'tarea.ruta_id')
            ->whereIn('ruta.jornada_id', $jornadas->pluck('id'))
            ->where('tarea.tipo', 'ENTREGA')->whereIn('tarea.estado', ['COMPLETADA', 'FALLIDA'])
            ->selectRaw('ruta.jornada_id, tarea.estado, count(*) as n')
            ->groupBy('ruta.jornada_id', 'tarea.estado')->get()->groupBy('jornada_id');
        $arqueos = Arqueo::whereIn('jornada_id', $jornadas->pluck('id'))->get()->keyBy('jornada_id');

        return response()->json(['data' => [
            ...$this->json($user),
            'vehiculos' => VehiculoAsignacion::with('vehiculo:id,placa,tipo_transporte')->where('user_id', $user->id)
                ->orderByDesc('desde')->limit(20)->get()->map(fn (VehiculoAsignacion $a) => [
                    'placa' => $a->vehiculo->placa, 'tipo' => $a->vehiculo->tipo_transporte,
                    'desde' => $a->desde->toDateString(), 'hasta' => $a->hasta?->toDateString(),
                ])->values(),
            'jornadas' => $jornadas->map(function (Jornada $j) use ($entregas, $arqueos) {
                $porEstado = ($entregas[$j->id] ?? collect())->pluck('n', 'estado');
                $arqueo = $arqueos[$j->id] ?? null;

                return [
                    'fecha' => $j->fecha->toDateString(),
                    'estado' => $j->estado,
                    'vehiculo' => $j->vehiculo?->placa,
                    'entregas' => (int) ($porEstado['COMPLETADA'] ?? 0),
                    'entregas_fallidas' => (int) ($porEstado['FALLIDA'] ?? 0),
                    'km' => $j->km_inicio !== null && $j->km_fin !== null ? $j->km_fin - $j->km_inicio : null,
                    // entregado - esperado: negativo = faltante.
                    'diferencia_caja' => $arqueo ? round((float) $arqueo->importe_entregado - (float) $arqueo->importe_esperado, 2) : null,
                ];
            })->values(),
            'calificaciones' => Calificacion::where('user_id', $user->id)->latest('id')->limit(20)
                ->get(['estrellas', 'comentario', 'origen', 'created_at'])
                ->map(fn ($c) => [...$c->only(['estrellas', 'comentario', 'origen']), 'fecha' => $c->created_at?->toIso8601String()])->values(),
        ]]);
    }

    /** Datos laborales. Nombre, rol, celular y sucursales se editan en Usuarios (ADM-04). */
    public function update(Request $request, int $persona): JsonResponse
    {
        $user = $this->consulta()->findOrFail($persona);
        $datos = $request->validate([
            'tipo_documento' => ['sometimes', 'nullable', Rule::exists('tipo_documento', 'codigo'), 'required_with:nro_documento'],
            'nro_documento' => ['sometimes', 'nullable', 'string', 'max:20'],
            'codigo_interno' => ['sometimes', 'nullable', 'string', 'max:20', Rule::unique('users', 'codigo_interno')->ignore($user->id)],
            'estado_personal' => ['sometimes', Rule::in(self::ESTADOS)],
            'zona_ids' => ['sometimes', 'array'],
            'zona_ids.*' => ['integer', Rule::exists('zona_reparto', 'id')],
        ], ['codigo_interno.unique' => 'Ese código interno ya lo tiene otra persona.']);

        $user->update(collect($datos)->except('zona_ids')->all());
        if (array_key_exists('zona_ids', $datos)) {
            $user->zonas()->sync($datos['zona_ids']); // ADM-05: zonas habituales
        }

        return response()->json(['data' => $this->json($this->consulta()->findOrFail($user->id))]);
    }

    private function consulta()
    {
        // Personal = todo usuario que no es un comercio (roles de sistema y los propios de la empresa).
        return User::whereNotIn('role', CatalogoPermisos::ROLES_PORTAL)
            ->with(['sucursales:id,abreviatura,name', 'zonas:id,codigo,nombre'])
            ->withAvg('calificaciones as puntaje', 'estrellas')
            ->withCount('calificaciones');
    }

    private function json(User $u): array
    {
        $vigente = VehiculoAsignacion::with('vehiculo:id,placa')->where('user_id', $u->id)->vigente()->first();

        return [
            'id' => $u->id,
            'nombre' => $u->name,
            'email' => $u->email,
            'celular' => $u->phone,
            'role' => $u->role,
            'roles' => $u->codigosRol(),
            'tipo_documento' => $u->tipo_documento,
            'nro_documento' => $u->nro_documento,
            'codigo_interno' => $u->codigo_interno,
            'estado_personal' => $u->estado_personal ?? 'ACTIVO',
            'acceso_activo' => (bool) $u->is_active,
            'sucursales' => $u->sucursales->map(fn ($s) => ['id' => $s->id, 'abreviatura' => $s->abreviatura, 'nombre' => $s->name])->values(),
            'zonas' => $u->zonas->map(fn ($z) => ['id' => $z->id, 'codigo' => $z->codigo, 'nombre' => $z->nombre])->values(),
            'vehiculo_actual' => $vigente ? ['id' => $vigente->vehiculo->id, 'placa' => $vigente->vehiculo->placa] : null,
            'puntaje' => $u->puntaje !== null ? round((float) $u->puntaje, 2) : null,
            'calificaciones_count' => (int) $u->calificaciones_count,
        ];
    }
}
