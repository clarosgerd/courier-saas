<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dispositivo;
use App\Models\User;
use App\Support\Plataforma\VersionApp;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Login de un usuario DE LA EMPRESA courier -- corre dentro de tenant.php, ya con el tenant inicializado. */
#[Group('Autenticación', description: 'Login con email y contraseña → token Bearer (Sanctum). Usuarios invitados entran con contraseña temporal y debe_cambiar_password = true.', weight: 0)]
class AuthController extends Controller
{
    /** @unauthenticated */
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            // App del mensajero: identificador del celular. La sesión queda atada a él (revocarlo la cierra).
            'dispositivo' => ['nullable', 'string', 'max:100'],
            // Apps móviles: versión instalada (1.2.3). Si no viene, se toma de `X-App-Version`.
            'version_app' => ['nullable', 'string', 'max:20', 'regex:'.VersionApp::FORMATO],
        ]);

        // Sin distinguir mayúsculas ni espacios: "Ana@Empresa.bo " es el mismo usuario.
        $user = User::whereRaw('lower(email) = ?', [mb_strtolower(trim($credentials['email']))])->first();

        // Los usuarios del portal StageCLI entran con código por WhatsApp (/cli/acceso), no acá.
        if (! $user || $user->role === 'cliente' || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => ['Credenciales inválidas.']]);
        }

        // Bloqueado desde StageADMIN (ADM-04): ni con la contraseña correcta.
        if (! $user->is_active) {
            throw ValidationException::withMessages(['email' => ['Tu usuario está bloqueado. Consultá con el administrador de tu empresa.']]);
        }

        // La versión de la app con la que entra queda en su registro (y en el de su celular).
        $version = $credentials['version_app'] ?? $request->header('X-App-Version');
        $version = VersionApp::valida($version) ? $version : null;
        $user->forceFill(['last_login_at' => now()] + ($version ? ['version_app' => $version, 'version_app_en' => now()] : []))->saveQuietly();
        if ($version && ! empty($credentials['dispositivo'])) {
            Dispositivo::where('identificador', $credentials['dispositivo'])->where('user_id', $user->id)
                ->update(['version_app' => $version]);
        }

        return response()->json([
            'user' => $this->perfil($user),
            'token' => $user->createToken(! empty($credentials['dispositivo']) ? Dispositivo::nombreToken($credentials['dispositivo']) : 'api')->plainTextToken,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->perfil($request->user()));
    }

    /**
     * Cambiar la contraseña propia. Obligatorio cuando `debe_cambiar_password` es true (usuario
     * invitado o con acceso restablecido): la app lo ve en /login y /me y manda acá. Cierra las
     * demás sesiones del usuario, deja abierta la actual.
     */
    public function cambiarPassword(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'actual' => ['required', 'string', 'current_password:sanctum'],
            'nueva' => ['required', 'string', 'confirmed', 'different:actual', Password::min(10)->letters()->numbers()],
        ], [
            'actual.current_password' => 'La contraseña actual no es correcta.',
            'nueva.different' => 'La contraseña nueva tiene que ser distinta de la actual.',
        ]);

        $user = $request->user();
        $user->update(['password' => $datos['nueva'], 'debe_cambiar_password' => false]);
        $user->tokens()->whereKeyNot($user->currentAccessToken()->id)->delete();

        return response()->json($this->perfil($user));
    }

    private function perfil(User $user): array
    {
        return [
            ...$user->only(['id', 'name', 'email', 'role']),
            // ADM-04: principal + adicionales (los permisos son la unión de todos).
            'roles' => $user->codigosRol(),
            'debe_cambiar_password' => (bool) $user->debe_cambiar_password,
            // Versión de la app móvil con la que entró por última vez (null si nunca usó una).
            'version_app' => $user->version_app,
            // ADM-04: lo que el usuario puede hacer (las apps muestran u ocultan menús con esto).
            'permisos' => $user->permisos(),
            /**
             * Roles por sucursal: los permisos que valen solo en algunas sucursales → ids de esas sucursales
             * (ej. `{"caja.gestionar": [2]}`; `{}` si no tiene). Para esas pantallas la app pide (o fija) la
             * sucursal y manda `sucursal_id`.
             *
             * @var array<string, list<int>>
             */
            'permisos_por_sucursal' => (object) $user->permisosLimitados(),
            'sucursales' => $user->sucursales()->get(['branches.id', 'abreviatura', 'name'])
                ->map(fn ($s) => ['id' => $s->id, 'abreviatura' => $s->abreviatura, 'nombre' => $s->name])->values(),
        ];
    }
}
