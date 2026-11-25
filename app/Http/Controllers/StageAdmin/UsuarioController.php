<?php

namespace App\Http\Controllers\StageAdmin;

use App\Actions\StageAdmin\AccesoUsuarioAction;
use App\Http\Controllers\Controller;
use App\Models\Rol;
use App\Models\User;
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
 */
#[Group('ADM-04 Usuarios y roles', weight: 4)]
class UsuarioController extends Controller
{
    public function __construct(private AccesoUsuarioAction $acceso) {}

    /** Roles asignables al personal: todos menos el de comercios. */
    private function reglaRol(): array
    {
        return ['string', Rule::exists('rol', 'codigo')->whereNot('codigo', 'merchant')];
    }

    private function exigirAdminParaRolAdmin(Request $request, ?string $rol, string $campo = 'role'): void
    {
        if ($rol === 'admin' && ! $request->user()->isAdmin()) {
            throw ValidationException::withMessages([$campo => 'Solo un administrador puede dar el rol de administrador.']);
        }
    }

    private function reglasAdicionales(): array
    {
        return [
            'roles_adicionales' => ['sometimes', 'array', 'max:10'],
            'roles_adicionales.*' => ['string', 'distinct', Rule::exists('rol', 'codigo')->whereNot('codigo', 'merchant')],
        ];
    }

    /** Guarda los adicionales (sin repetir el principal). */
    private function sincronizarAdicionales(User $user, array $codigos): void
    {
        $ids = Rol::whereIn('codigo', array_diff($codigos, [$user->role]))->pluck('id');
        $user->rolesAdicionales()->sync($ids);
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
            ->where('role', '<>', 'merchant')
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
        $datos = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:30'],
            'role' => ['required', ...$this->reglaRol()],
            'sucursal_ids' => ['sometimes', 'array'],
            'sucursal_ids.*' => ['integer', Rule::exists('branches', 'id')],
            ...$this->reglasAdicionales(),
        ], ['email.unique' => 'Ya hay un usuario con ese correo en la empresa.', 'role.exists' => 'Ese rol no existe.', 'roles_adicionales.*.exists' => 'Ese rol no existe.']);
        $this->exigirAdminParaRolAdmin($request, $datos['role']);
        $this->exigirAdminParaRolAdmin($request, in_array('admin', $datos['roles_adicionales'] ?? [], true) ? 'admin' : null, 'roles_adicionales');

        $resultado = $this->acceso->invitar($datos);
        if (! empty($datos['roles_adicionales'])) {
            $this->sincronizarAdicionales($resultado['usuario'], $datos['roles_adicionales']);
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
        $datos = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'role' => ['sometimes', ...$this->reglaRol()],
            'sucursal_ids' => ['sometimes', 'array'],
            'sucursal_ids.*' => ['integer', Rule::exists('branches', 'id')],
            ...$this->reglasAdicionales(),
        ], ['role.exists' => 'Ese rol no existe.', 'roles_adicionales.*.exists' => 'Ese rol no existe.']);

        if (array_key_exists('roles_adicionales', $datos)) {
            $antes = $user->rolesAdicionales()->pluck('codigo')->sort()->values()->all();
            $despues = collect($datos['roles_adicionales'])->reject(fn ($c) => $c === ($datos['role'] ?? $user->role))->sort()->values()->all();
            if ($antes !== $despues) {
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
            $adicionales = $datos['roles_adicionales'] ?? $user->rolesAdicionales()->pluck('codigo')->all();
            if ($datos['role'] !== 'admin' && ! in_array('admin', $adicionales, true)) {
                $this->acceso->exigirOtroAdminActivo($user);
            }
        }

        DB::transaction(function () use ($user, $datos) {
            $user->update(collect($datos)->only(['name', 'phone', 'role'])->all());
            if (array_key_exists('roles_adicionales', $datos)) {
                $this->sincronizarAdicionales($user, $datos['roles_adicionales']);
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
        return User::with('sucursales:id,abreviatura,name')->where('role', '<>', 'merchant')->findOrFail($id);
    }

    private function json(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'role' => $u->role,
            'roles_adicionales' => $u->rolesAdicionales()->orderBy('codigo')->pluck('codigo')->all(),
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
