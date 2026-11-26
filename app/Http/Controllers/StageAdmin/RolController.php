<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Rol;
use App\Models\User;
use App\Support\Permisos\CatalogoPermisos;
use App\Support\UltimoCambio;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-04 pestaña Roles: matriz de permisos agrupada por módulo. Los roles de sistema
 * no se borran ni cambian de código; el admin tiene todo y su matriz no se edita. Los roles propios
 * de la empresa (ej. "supervisor") se arman con cualquier combinación y se asignan en Usuarios.
 *
 * Ver la lista: quien tenga `usuario.gestionar`. Crear/editar/borrar roles: solo un admin (si no,
 * alguien con `usuario.gestionar` podría darse a sí mismo cualquier permiso).
 */
#[Group('ADM-04 Usuarios y roles', weight: 4)]
class RolController extends Controller
{
    /** Catálogo de permisos agrupado por módulo (filas de la matriz). */
    public function permisos(): JsonResponse
    {
        return response()->json(['data' => collect(CatalogoPermisos::MODULOS)->map(fn ($nombre, $modulo) => [
            'modulo' => $modulo, 'nombre' => $nombre,
            'permisos' => collect(CatalogoPermisos::PERMISOS)->filter(fn ($p) => $p['modulo'] === $modulo)
                ->map(fn ($p, $codigo) => ['codigo' => $codigo, 'descripcion' => $p['descripcion']])->values(),
        ])->values()]);
    }

    /** Roles del personal (sin el de comercios), con sus permisos y cuántos usuarios lo tienen. */
    public function index(): JsonResponse
    {
        $roles = Rol::whereNotIn('codigo', CatalogoPermisos::ROLES_PORTAL)->withCount('usuarios')->orderByDesc('es_sistema')->orderBy('id')->get();

        return response()->json(['data' => $roles->map(fn (Rol $r) => $this->json($r))]);
    }

    public function show(Rol $rol): JsonResponse
    {
        return response()->json(['data' => [...$this->json($rol->loadCount('usuarios')), 'ultimo_cambio' => UltimoCambio::de($rol)]]);
    }

    #[BodyParameter('codigo', type: 'string', description: 'Minúsculas, números y guión bajo (ej. supervisor_log).', required: true)]
    #[BodyParameter('nombre', type: 'string', required: true)]
    #[BodyParameter('descripcion', type: 'string|null')]
    #[BodyParameter('permisos', type: 'list<string>', description: 'Códigos de GET /admin/permisos.', required: true)]
    public function store(Request $request): JsonResponse
    {
        $this->soloAdmin($request);
        if ($request->has('codigo')) {
            $request->merge(['codigo' => Str::lower(trim((string) $request->input('codigo')))]);
        }
        $d = $request->validate([
            'codigo' => ['required', 'string', 'max:30', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('rol', 'codigo')],
            'nombre' => ['required', 'string', 'max:80'],
            'descripcion' => ['nullable', 'string', 'max:255'],
            ...$this->reglasPermisos(requerido: true),
        ], ['codigo.unique' => 'Ya hay un rol con ese código.']);

        $rol = DB::transaction(function () use ($d) {
            $rol = Rol::create(['codigo' => $d['codigo'], 'nombre' => $d['nombre'], 'descripcion' => $d['descripcion'] ?? null]);
            $rol->sincronizarPermisos($d['permisos']);
            $this->registrar($rol, [], $d['permisos']);

            return $rol;
        });

        return response()->json(['data' => $this->json($rol->loadCount('usuarios'))], 201);
    }

    #[BodyParameter('nombre', type: 'string')]
    #[BodyParameter('descripcion', type: 'string|null')]
    #[BodyParameter('permisos', type: 'list<string>', description: 'Reemplaza la matriz completa del rol. El admin no se edita.')]
    public function update(Request $request, Rol $rol): JsonResponse
    {
        $this->soloAdmin($request);
        $d = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:80'],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:255'],
            ...$this->reglasPermisos(requerido: false),
        ]);
        if ($rol->codigo === 'admin' && isset($d['permisos'])) {
            throw ValidationException::withMessages(['permisos' => 'El administrador tiene todos los permisos; su matriz no se edita.']);
        }
        if (in_array($rol->codigo, CatalogoPermisos::ROLES_PORTAL, true)) {
            throw ValidationException::withMessages(['rol' => 'Los roles de clientes (comercios y portal) no se editan desde acá.']);
        }

        DB::transaction(function () use ($rol, $d) {
            $rol->update(collect($d)->only(['nombre', 'descripcion'])->all());
            if (isset($d['permisos'])) {
                $antes = $rol->permisos();
                $rol->sincronizarPermisos($d['permisos']);
                $this->registrar($rol, $antes, $d['permisos']);
            }
        });

        return response()->json(['data' => [...$this->json($rol->fresh()->loadCount('usuarios')), 'ultimo_cambio' => UltimoCambio::de($rol)]]);
    }

    /** Solo roles propios y sin usuarios asignados. */
    public function destroy(Request $request, Rol $rol): JsonResponse
    {
        $this->soloAdmin($request);
        if ($rol->es_sistema) {
            throw ValidationException::withMessages(['rol' => 'Los roles de sistema no se borran.']);
        }
        if ($n = User::conRol($rol->codigo)->count()) {
            throw ValidationException::withMessages(['rol' => "El rol tiene {$n} usuario(s): asignales otro rol antes de borrarlo."]);
        }
        $rol->delete();

        return response()->json(null, 204);
    }

    private function reglasPermisos(bool $requerido): array
    {
        return [
            'permisos' => [$requerido ? 'present' : 'sometimes', 'array'],
            'permisos.*' => ['string', Rule::in(array_keys(CatalogoPermisos::PERMISOS))],
        ];
    }

    private function soloAdmin(Request $request): void
    {
        if (! $request->user()->isAdmin()) {
            abort(response()->json(['message' => 'Solo un administrador puede modificar los roles y sus permisos.', 'codigo' => 'SIN_PERMISO'], 403));
        }
    }

    /** "Último cambio por… el…": qué permisos se agregaron y quitaron (activity_log). */
    private function registrar(Rol $rol, array $antes, array $despues): void
    {
        $agregados = array_values(array_diff($despues, $antes));
        $quitados = array_values(array_diff($antes, $despues));
        if ($agregados || $quitados) {
            activity()->performedOn($rol)->causedBy(auth('sanctum')->user())->event('permisos')
                ->withProperties(['agregados' => $agregados, 'quitados' => $quitados])
                ->log('Permisos: '.implode(', ', array_filter([
                    $agregados ? '+'.implode(' +', $agregados) : null,
                    $quitados ? '-'.implode(' -', $quitados) : null,
                ])));
        }
    }

    private function json(Rol $r): array
    {
        $permisos = $r->codigo === 'admin' ? CatalogoPermisos::deAdmin() : $r->permisos();

        return [
            'id' => $r->id, 'codigo' => $r->codigo, 'nombre' => $r->nombre, 'descripcion' => $r->descripcion,
            'es_sistema' => $r->es_sistema,
            'editable' => $r->codigo !== 'admin',
            'permisos' => $permisos,
            // Matriz: por módulo, cada permiso con su casilla.
            'matriz' => collect(CatalogoPermisos::MODULOS)->map(fn ($nombre, $modulo) => [
                'modulo' => $modulo,
                'permisos' => collect(CatalogoPermisos::PERMISOS)->filter(fn ($p) => $p['modulo'] === $modulo)
                    ->map(fn ($p, $codigo) => ['codigo' => $codigo, 'activo' => in_array($codigo, $permisos, true)])->values(),
            ])->values(),
            // Con este rol como principal o adicional.
            'usuarios' => User::conRol($r->codigo)->count(),
        ];
    }
}
