<?php

namespace App\Http\Controllers\StageAdmin;

use App\Actions\StageAdmin\AccesoUsuarioAction;
use App\Http\Controllers\Controller;
use App\Models\Rol;
use App\Models\User;
use App\Support\Permisos\CatalogoPermisos;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-04 Usuarios y roles (solo admin). Personal de la empresa: los clientes
 * e-commerce (`merchant`) se dan de alta por Clientes (ADM-10), no acá.
 *
 * Roles: `role` es el rol principal (define quién es: mensajero, admin…) y `roles_adicionales`
 * suman permisos (los permisos efectivos son la unión). Roles de la tabla `rol`: los de sistema o
 * los propios de la empresa (RolController). Dar el rol admin (principal o adicional) o tocarle
 * los roles a un admin solo lo puede hacer otro admin; nadie se cambia sus propios roles.
 *
 * Roles por sucursal: cada adicional es `"cajero"` (todas las sucursales) o
 * `{"codigo": "cajero", "sucursal_id": 3}` (solo esa). El principal y el admin valen en todas.
 */
#[Group('ADM-04 Usuarios y roles', weight: 4)]
class UsuarioController extends Controller
{
    public function __construct(private AccesoUsuarioAction $acceso) {}

    /** Roles asignables al personal: todos menos el de comercios. */
    private function reglaRol(): array
    {
        return ['string', Rule::exists('rol', 'codigo')->whereNotIn('codigo', CatalogoPermisos::ROLES_PORTAL)];
    }

    private function exigirAdminParaRolAdmin(Request $request, ?string $rol, string $campo = 'role'): void
    {
        if ($rol === 'admin' && ! $request->user()->isAdmin()) {
            throw ValidationException::withMessages([$campo => 'Solo un administrador puede dar el rol de administrador.']);
        }
    }

    /** `"cajero"` → `{"codigo": "cajero", "sucursal_id": null}`, para validar todo igual. */
    private function normalizarAdicionales(Request $request): void
    {
        if (is_array($request->input('roles_adicionales'))) {
            $request->merge(['roles_adicionales' => array_map(
                fn ($r) => is_array($r) ? ['codigo' => $r['codigo'] ?? null, 'sucursal_id' => $r['sucursal_id'] ?? null] : ['codigo' => $r, 'sucursal_id' => null],
                $request->input('roles_adicionales'),
            )]);
        }
    }

    private function reglasAdicionales(): array
    {
        return [
            'roles_adicionales' => ['sometimes', 'array', 'max:20'],
            'roles_adicionales.*' => ['array'],
            'roles_adicionales.*.codigo' => ['required', 'string', Rule::exists('rol', 'codigo')->whereNotIn('codigo', CatalogoPermisos::ROLES_PORTAL)],
            'roles_adicionales.*.sucursal_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
        ];
    }

    private const MENSAJES_ADICIONALES = ['roles_adicionales.*.codigo.exists' => 'Ese rol no existe.', 'roles_adicionales.*.sucursal_id.exists' => 'Esa sucursal no existe.'];

    /**
     * Adicionales sin repetir y sin el principal (que ya vale en todas). El admin no se limita a una
     * sucursal.
     *
     * @return list<array{codigo: string, sucursal_id: ?int}>
     */
    private function adicionales(array $lista, string $principal): array
    {
        $limpios = collect($lista)->reject(fn ($r) => $r['codigo'] === $principal)
            ->map(fn ($r) => ['codigo' => $r['codigo'], 'sucursal_id' => $r['sucursal_id'] !== null ? (int) $r['sucursal_id'] : null])
            ->unique(fn ($r) => $r['codigo'].'@'.($r['sucursal_id'] ?? '*'))->values();
        if ($limpios->contains(fn ($r) => $r['codigo'] === 'admin' && $r['sucursal_id'] !== null)) {
            throw ValidationException::withMessages(['roles_adicionales' => 'El rol administrador vale en todas las sucursales: no se limita a una.']);
        }

        return $limpios->all();
    }

    /** @return list<string> claves "codigo@sucursal" para comparar antes/después */
    private function claves(array $adicionales): array
    {
        return collect($adicionales)->map(fn ($r) => $r['codigo'].'@'.($r['sucursal_id'] ?? '*'))->sort()->values()->all();
    }

    /** @return list<array{codigo: string, sucursal_id: ?int}> */
    private function adicionalesActuales(User $user): array
    {
        return $user->rolesAdicionales()->get()->map(fn ($r) => ['codigo' => $r->codigo, 'sucursal_id' => $r->pivot->sucursal_id])->all();
    }

    private function sincronizarAdicionales(User $user, array $adicionales): void
    {
        $ids = Rol::whereIn('codigo', array_column($adicionales, 'codigo'))->pluck('id', 'codigo');
        DB::table('rol_user')->where('user_id', $user->id)->delete();
        DB::table('rol_user')->insert(array_map(fn ($r) => ['user_id' => $user->id, 'rol_id' => $ids[$r['codigo']], 'sucursal_id' => $r['sucursal_id']], $adicionales));
        $user->olvidarPermisos();
    }

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'role' => ['sometimes', 'string', 'max:30'],
            'activo' => ['sometimes', 'boolean'],
            'sucursal_id' => ['sometimes', 'integer'],
            'q' => ['sometimes', 'string', 'max:100'],
        ]);

        $pagina = User::with('sucursales:id,abreviatura,name')
            ->whereNotIn('role', CatalogoPermisos::ROLES_PORTAL)
            ->when($filtros['role'] ?? null, fn ($q, $rol) => $q->conRol($rol))
            ->when(isset($filtros['activo']), fn ($q) => $q->where('is_active', $request->boolean('activo')))
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->where(fn ($w) => $w
                ->whereHas('sucursales', fn ($s) => $s->whereKey($id))->orWhereDoesntHave('sucursales')))
            ->when($filtros['q'] ?? null, fn ($q, $texto) => $q->where(fn ($w) => $w
                ->where('name', 'ilike', "%{$texto}%")->orWhere('email', 'ilike', "%{$texto}%")))
            ->orderByDesc('is_active')->orderBy('name')
            ->paginate(50);

        return response()->json([
            'data' => collect($pagina->items())->map(fn (User $u) => $this->json($u)),
            'meta' => ['current_page' => $pagina->currentPage(), 'last_page' => $pagina->lastPage(), 'total' => $pagina->total()],
        ]);
    }

    public function show(int $usuario): JsonResponse
    {
        return response()->json(['data' => $this->json($this->personal($usuario))]);
    }

    /** Invitar: crea el usuario con contraseña temporal y se la manda por correo. */
    public function store(Request $request): JsonResponse
    {
        $this->normalizarAdicionales($request);
        $datos = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:30'],
            'role' => ['required', ...$this->reglaRol()],
            'sucursal_ids' => ['sometimes', 'array'],
            'sucursal_ids.*' => ['integer', Rule::exists('branches', 'id')],
            ...$this->reglasAdicionales(),
        ], ['email.unique' => 'Ya hay un usuario con ese correo en la empresa.', 'role.exists' => 'Ese rol no existe.', ...self::MENSAJES_ADICIONALES]);
        $adicionales = $this->adicionales($datos['roles_adicionales'] ?? [], $datos['role']);
        $this->exigirAdminParaRolAdmin($request, $datos['role']);
        $this->exigirAdminParaRolAdmin($request, in_array('admin', array_column($adicionales, 'codigo'), true) ? 'admin' : null, 'roles_adicionales');

        $resultado = $this->acceso->invitar($datos);
        if ($adicionales) {
            $this->sincronizarAdicionales($resultado['usuario'], $adicionales);
        }

        return response()->json(['data' => [
            ...$this->json($resultado['usuario']->load('sucursales')),
            'password_temporal' => $resultado['password_temporal'],
            'correo_enviado' => $resultado['correo_enviado'],
        ]], 201);
    }

    public function update(Request $request, int $usuario): JsonResponse
    {
        $user = $this->personal($usuario);
        $this->normalizarAdicionales($request);
        $datos = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'role' => ['sometimes', ...$this->reglaRol()],
            'sucursal_ids' => ['sometimes', 'array'],
            'sucursal_ids.*' => ['integer', Rule::exists('branches', 'id')],
            ...$this->reglasAdicionales(),
        ], ['role.exists' => 'Ese rol no existe.', ...self::MENSAJES_ADICIONALES]);

        $nuevos = array_key_exists('roles_adicionales', $datos) ? $this->adicionales($datos['roles_adicionales'], $datos['role'] ?? $user->role) : null;
        if ($nuevos !== null) {
            $antes = array_column($this->adicionalesActuales($user), 'codigo');
            $despues = array_column($nuevos, 'codigo');
            if ($this->claves($this->adicionalesActuales($user)) !== $this->claves($nuevos)) {
                if ($user->is($request->user())) {
                    throw ValidationException::withMessages(['roles_adicionales' => 'No podés cambiar tus propios roles.']);
                }
                if (($user->isAdmin() || in_array('admin', $despues, true)) && ! $request->user()->isAdmin()) {
                    throw ValidationException::withMessages(['roles_adicionales' => 'Solo un administrador puede tocar los roles de un administrador.']);
                }
                // Si le sacan el admin adicional, la empresa no puede quedarse sin admin activo.
                if (in_array('admin', $antes, true) && ! in_array('admin', $despues, true) && ($datos['role'] ?? $user->role) !== 'admin') {
                    $this->acceso->exigirOtroAdminActivo($user);
                }
            }
        }

        if (isset($datos['role']) && $datos['role'] !== $user->role) {
            if ($user->is($request->user())) {
                throw ValidationException::withMessages(['role' => 'No podés cambiar tu propio rol.']);
            }
            $this->exigirAdminParaRolAdmin($request, $datos['role']);
            if ($user->isAdmin() && ! $request->user()->isAdmin()) {
                throw ValidationException::withMessages(['role' => 'Solo un administrador puede cambiar el rol de otro administrador.']);
            }
            // Si sigue siendo admin por un rol adicional, no deja a la empresa sin admin.
            $adicionales = array_column($nuevos ?? $this->adicionalesActuales($user), 'codigo');
            if ($datos['role'] !== 'admin' && ! in_array('admin', $adicionales, true)) {
                $this->acceso->exigirOtroAdminActivo($user);
            }
        }

        DB::transaction(function () use ($user, $datos, $nuevos) {
            $user->update(collect($datos)->only(['name', 'phone', 'role'])->all());
            if ($nuevos !== null) {
                $this->sincronizarAdicionales($user, $nuevos);
            }
            if (array_key_exists('sucursal_ids', $datos)) {
                $user->sucursales()->sync($datos['sucursal_ids']);
            }
        });

        return response()->json(['data' => $this->json($user->fresh('sucursales'))]);
    }

    public function bloquear(Request $request, int $usuario): JsonResponse
    {
        return response()->json(['data' => $this->json($this->acceso->bloquear($this->personal($usuario), $request->user()))]);
    }

    public function desbloquear(int $usuario): JsonResponse
    {
        return response()->json(['data' => $this->json($this->acceso->desbloquear($this->personal($usuario)))]);
    }

    /** Contraseña temporal nueva + cierra sus sesiones. */
    public function restablecerAcceso(int $usuario): JsonResponse
    {
        $resultado = $this->acceso->restablecer($this->personal($usuario));

        return response()->json(['data' => [
            ...$this->json($resultado['usuario']),
            'password_temporal' => $resultado['password_temporal'],
            'correo_enviado' => $resultado['correo_enviado'],
        ]]);
    }

    private function personal(int $id): User
    {
        return User::with('sucursales:id,abreviatura,name')->whereNotIn('role', CatalogoPermisos::ROLES_PORTAL)->findOrFail($id);
    }

    private function json(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'role' => $u->role,
            // Cada adicional con su sucursal (null = vale en todas).
            'roles_adicionales' => DB::table('rol_user')->join('rol', 'rol.id', '=', 'rol_user.rol_id')
                ->leftJoin('branches', 'branches.id', '=', 'rol_user.sucursal_id')->where('rol_user.user_id', $u->id)
                ->orderBy('rol.codigo')->orderBy('branches.abreviatura')
                ->get(['rol.codigo', 'branches.id as sucursal_id', 'branches.abreviatura'])
                ->map(fn ($r) => ['codigo' => $r->codigo, 'sucursal' => $r->sucursal_id ? ['id' => $r->sucursal_id, 'abreviatura' => $r->abreviatura] : null])->all(),
            'permisos' => $u->permisos(),
            'is_active' => (bool) $u->is_active,
            'debe_cambiar_password' => (bool) $u->debe_cambiar_password,
            'last_login_at' => $u->last_login_at?->toIso8601String(),
            // Vacío = trabaja en todas las sucursales.
            'sucursales' => $u->sucursales->map(fn ($s) => ['id' => $s->id, 'abreviatura' => $s->abreviatura, 'nombre' => $s->name])->values(),
            'created_at' => $u->created_at?->toIso8601String(),
        ];
    }
}
