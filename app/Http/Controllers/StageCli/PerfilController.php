<?php

namespace App\Http\Controllers\StageCli;

use App\Jobs\SendWhatsAppPlantilla;
use App\Models\ClienteUsuario;
use App\Models\User;
use App\Support\Cli\CodigoAcceso;
use App\Support\Cli\PreferenciasNotificacion;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * StageCLI · CLI-18 Perfil, usuarios y notificaciones.
 *
 * - Mi cuenta: datos del usuario y, para el administrador de la cuenta, los de la cuenta y la
 *   factura. El celular se cambia verificando el nuevo con un código.
 * - Usuarios (solo cuentas corporativas, solo su administrador): empleados del NIT; cada uno entra
 *   con NIT + su usuario o correo + su celular. Se marca si puede enviar a la cuenta corriente.
 * - Notificaciones: matriz evento × canal de los avisos al remitente (la define el administrador).
 * - Sesiones activas: equipos con sesión abierta; cerrar una o todas las demás.
 */
#[Group('CLI-18 Perfil', weight: 18)]
class PerfilController extends CliController
{
    public function __construct(private CodigoAcceso $codigos) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->perfil($this->clienteUsuario($request))]);
    }

    #[BodyParameter('nombre', type: 'string')]
    #[BodyParameter('email', type: 'string|null')]
    #[BodyParameter('cargo', type: 'string|null')]
    #[BodyParameter('cuenta', type: 'array{email?: string|null, razon_social?: string|null, nit?: string|null}', description: 'Solo el administrador: correo de la cuenta y datos de facturación (el NIT de una cuenta corporativa no se cambia).')]
    public function update(Request $request): JsonResponse
    {
        $cu = $this->clienteUsuario($request);
        $cliente = $cu->cliente;
        $d = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:120'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', function (string $attr, mixed $valor, \Closure $fail) use ($cliente, $cu) {
                if ($valor && ClienteUsuario::where('cliente_id', $cliente->id)->whereKeyNot($cu->id)->whereRaw('lower(email) = lower(?)', [(string) $valor])->exists()) {
                    $fail('Ese correo ya es de otro usuario de tu cuenta.');
                }
            }],
            'cargo' => ['sometimes', 'nullable', 'string', 'max:80'],
            'cuenta' => ['sometimes', 'array'],
            'cuenta.email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'cuenta.razon_social' => ['sometimes', 'nullable', 'string', 'max:200'],
            'cuenta.nit' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);
        if (isset($d['cuenta'])) {
            $this->exigirAdmin($cu);
            if ($cliente->tipo_persona === 'CORPORATIVO' && array_key_exists('nit', $d['cuenta']) && $d['cuenta']['nit'] !== $cliente->nit) {
                throw ValidationException::withMessages(['cuenta.nit' => 'El NIT es la llave de la cuenta corporativa: no se cambia desde acá.']);
            }
        }

        DB::transaction(function () use ($cu, $cliente, $d) {
            $cu->update(collect($d)->only(['nombre', 'email', 'cargo'])->all());
            if (isset($d['cuenta'])) {
                $cliente->update($d['cuenta']);
            }
            if (isset($d['nombre']) && $cu->user_id) {
                User::whereKey($cu->user_id)->update(['name' => $d['nombre']]);
            }
        });

        return response()->json(['data' => $this->perfil($cu->fresh('cliente'))]);
    }

    /** Cambiar el celular (paso 1): manda un código al celular nuevo. */
    #[BodyParameter('celular', type: 'string', required: true)]
    public function celular(Request $request): JsonResponse
    {
        $cu = $this->clienteUsuario($request);
        $d = $request->validate(['celular' => ['required', 'string', 'max:20', 'regex:/^\+?[\d\s-]{7,20}$/']]);
        $nuevo = CodigoAcceso::normalizar($d['celular']);
        $usado = ClienteUsuario::where('cliente_id', $cu->cliente_id)->whereKeyNot($cu->id)->whereNotNull('celular')->get()
            ->contains(fn ($u) => CodigoAcceso::normalizar($u->celular) === $nuevo);
        if ($usado) {
            throw ValidationException::withMessages(['celular' => 'Ese celular ya es de otro usuario de tu cuenta.']);
        }
        if ($this->codigos->bloqueadoHasta($d['celular'])) {
            abort(response()->json(['message' => 'Demasiados intentos. Prueba más tarde.', 'codigo' => 'OTP_BLOQUEADO'], 429));
        }
        if ($espera = $this->codigos->esperaReenvio($d['celular'])) {
            abort(response()->json(['message' => "Espera {$espera} segundos para pedir otro código.", 'codigo' => 'REENVIO_PRONTO', 'reenviar_en' => $espera], 429));
        }
        $otp = $this->codigos->emitir('CELULAR', $d['celular'], $cu->id, ['celular' => $d['celular']]);

        return response()->json(['solicitud' => $otp->solicitud, 'enviado_a' => CodigoAcceso::enmascarar($d['celular']), 'reenviar_en' => CodigoAcceso::REENVIO_SEG]);
    }

    /** Cambiar el celular (paso 2): con el código, queda el nuevo. */
    #[BodyParameter('solicitud', type: 'string', required: true)]
    #[BodyParameter('codigo', type: 'string', required: true)]
    public function verificarCelular(Request $request): JsonResponse
    {
        $cu = $this->clienteUsuario($request);
        $d = $request->validate(['solicitud' => ['required', 'string', 'max:64'], 'codigo' => ['required', 'string', 'size:6']]);
        [$otp, $error, $quedan] = $this->codigos->verificar($d['solicitud'], $d['codigo'], 'CELULAR');
        if ($error === 'BLOQUEADO') {
            abort(response()->json(['message' => 'Demasiados intentos. Prueba más tarde.', 'codigo' => 'OTP_BLOQUEADO'], 429));
        }
        if ($error || $otp->cliente_usuario_id !== $cu->id) {
            throw ValidationException::withMessages(['codigo' => $error === 'INCORRECTO' ? "Código incorrecto. Te quedan {$quedan} intentos." : 'Código incorrecto. Pide uno nuevo.']);
        }
        $celular = $otp->datos['celular'];
        DB::transaction(function () use ($cu, $celular) {
            $cu->update(['celular' => $celular]);
            if ($cu->es_admin && $cu->cliente->tipo_persona === 'NATURAL') {
                $cu->cliente->update(['celular' => $celular]);
            }
        });

        return response()->json(['data' => $this->perfil($cu->fresh('cliente'))]);
    }

    // ---- Usuarios del NIT -------------------------------------------------------------------

    public function usuarios(Request $request): JsonResponse
    {
        $cu = $this->exigirAdminCorporativo($request);
        $lista = ClienteUsuario::with('user:id,last_login_at')->where('cliente_id', $cu->cliente_id)->orderByDesc('activo')->orderBy('nombre')->get();

        return response()->json(['data' => $lista->map(fn (ClienteUsuario $u) => $this->usuarioJson($u))->values()]);
    }

    #[BodyParameter('nombre', type: 'string', required: true)]
    #[BodyParameter('carnet', type: 'string|null')]
    #[BodyParameter('usuario', type: 'string|null', description: 'Usuario de ingreso (o el correo): uno de los dos es obligatorio.')]
    #[BodyParameter('email', type: 'string|null')]
    #[BodyParameter('celular', type: 'string', description: 'Le llega el aviso y el código de ingreso.', required: true)]
    #[BodyParameter('cargo', type: 'string|null')]
    #[BodyParameter('area', type: 'string|null')]
    #[BodyParameter('es_admin', type: 'bool', description: 'Rol Administrador (gestiona usuarios y la cuenta) o Usuario.')]
    #[BodyParameter('puede_credito', type: 'bool', description: 'Puede enviar a la cuenta corriente del NIT.')]
    public function crearUsuario(Request $request): JsonResponse
    {
        $admin = $this->exigirAdminCorporativo($request);
        $d = $this->validarUsuario($request, $admin, null);
        $nuevo = ClienteUsuario::create([...$d, 'cliente_id' => $admin->cliente_id, 'activo' => true,
            'es_admin' => $d['es_admin'] ?? false, 'puede_credito' => $d['puede_credito'] ?? true]);
        // Invitación por WhatsApp: entra con el NIT, su usuario o correo y su celular.
        SendWhatsAppPlantilla::dispatch($nuevo->celular, 'plantilla_invitacion_cliente', [
            $nuevo->nombre, (string) ($admin->cliente->razon_social ?: $admin->cliente->nombre), (string) (tenant('name') ?? config('app.name')),
        ]);

        return response()->json(['data' => $this->usuarioJson($nuevo)], 201);
    }

    public function editarUsuario(Request $request, int $usuario): JsonResponse
    {
        $admin = $this->exigirAdminCorporativo($request);
        $u = ClienteUsuario::where('cliente_id', $admin->cliente_id)->findOrFail($usuario);
        $d = $this->validarUsuario($request, $admin, $u);
        if ($u->id === $admin->id && ((array_key_exists('activo', $d) && ! $d['activo']) || (array_key_exists('es_admin', $d) && ! $d['es_admin']))) {
            throw ValidationException::withMessages(['usuario' => 'No puedes desactivarte ni quitarte el rol de administrador a ti mismo.']);
        }

        DB::transaction(function () use ($u, $d) {
            $u->update($d);
            if (! $u->activo && $u->user_id) {
                PersonalAccessToken::where('tokenable_type', User::class)->where('tokenable_id', $u->user_id)->delete(); // sale de todos lados
            }
        });

        return response()->json(['data' => $this->usuarioJson($u->fresh('user'))]);
    }

    // ---- Notificaciones ---------------------------------------------------------------------

    public function notificaciones(Request $request): JsonResponse
    {
        return response()->json(['data' => PreferenciasNotificacion::matriz($this->cliente($request))]);
    }

    #[BodyParameter('eventos', type: 'array<string, list<string>>', description: 'Por evento (REGISTRADO, RECOGIDO, EN_CAMINO, ENTREGADO, INTENTO_FALLIDO, CAMBIO_DESTINATARIO), los canales activos (WHATSAPP, EMAIL, PUSH).', required: true)]
    public function guardarNotificaciones(Request $request): JsonResponse
    {
        $cu = $this->clienteUsuario($request);
        $this->exigirAdmin($cu);
        $d = $request->validate([
            'eventos' => ['required', 'array'],
            'eventos.*' => ['array'],
            'eventos.*.*' => [Rule::in(array_keys(PreferenciasNotificacion::CANALES))],
        ]);
        $desconocidos = array_diff(array_keys($d['eventos']), array_keys(PreferenciasNotificacion::EVENTOS));
        if ($desconocidos) {
            throw ValidationException::withMessages(['eventos' => 'Eventos desconocidos: '.implode(', ', $desconocidos).'.']);
        }
        $cliente = $cu->cliente;
        $cliente->update(['preferencias_notificacion' => [...PreferenciasNotificacion::de($cliente), ...array_map(fn ($c) => array_values(array_unique($c)), $d['eventos'])]]);

        return response()->json(['data' => PreferenciasNotificacion::matriz($cliente->fresh())]);
    }

    // ---- Sesiones ---------------------------------------------------------------------------

    public function sesiones(Request $request): JsonResponse
    {
        $actual = $request->user()->currentAccessToken()->id;
        $tokens = $request->user()->tokens()->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('last_used_at')->orderByDesc('id')->get();

        return response()->json(['data' => $tokens->map(fn ($t) => [
            'id' => $t->id,
            /** Equipo o app ("Chrome", "Android"…). */
            'equipo' => str_starts_with($t->name, 'cli:') ? substr($t->name, 4) : $t->name,
            'creada_en' => $t->created_at?->toIso8601String(),
            'ultimo_uso' => $t->last_used_at?->toIso8601String(),
            'expira_en' => $t->expires_at?->toIso8601String(),
            'actual' => $t->id === $actual,
        ])->values()]);
    }

    public function cerrarSesion(Request $request, int $sesion): JsonResponse
    {
        $token = $request->user()->tokens()->findOrFail($sesion);
        $token->delete();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    /** "Cerrar todas las demás". */
    public function cerrarOtras(Request $request): JsonResponse
    {
        $cerradas = $request->user()->tokens()->whereKeyNot($request->user()->currentAccessToken()->id)->delete();

        return response()->json(['message' => $cerradas === 1 ? 'Se cerró 1 sesión.' : "Se cerraron {$cerradas} sesiones.", 'cerradas' => $cerradas]);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function perfil(ClienteUsuario $cu): array
    {
        $c = $cu->cliente;

        return [
            'usuario' => [
                'id' => $cu->id, 'nombre' => $cu->nombre, 'usuario' => $cu->usuario, 'email' => $cu->email, 'celular' => $cu->celular,
                'cargo' => $cu->cargo, 'area' => $cu->area, 'es_admin' => (bool) $cu->es_admin, 'puede_credito' => (bool) $cu->puede_credito,
            ],
            'cuenta' => [
                'codigo' => $c->codigo, 'tipo_persona' => $c->tipo_persona, 'nombre' => $c->nombre, 'email' => $c->email, 'celular' => $c->celular,
                'documento' => $c->nro_documento ? ['tipo' => $c->tipo_documento_codigo, 'numero' => $c->nro_documento, 'complemento' => $c->complemento_doc] : null,
                'modalidad_pago' => $c->modalidad_pago, 'estado' => $c->estado,
            ],
            /** "Datos para tu factura". */
            'factura' => ['nit_ci' => $c->nit ?: $c->nro_documento, 'razon_social' => $c->razon_social ?: $c->nombre],
        ];
    }

    private function usuarioJson(ClienteUsuario $u): array
    {
        return [
            'id' => $u->id, 'nombre' => $u->nombre, 'carnet' => $u->nro_documento, 'usuario' => $u->usuario, 'email' => $u->email,
            'celular' => $u->celular, 'cargo' => $u->cargo, 'area' => $u->area,
            /** Administrador o Usuario. */
            'rol' => $u->es_admin ? 'ADMINISTRADOR' : 'USUARIO',
            'puede_credito' => (bool) $u->puede_credito, 'activo' => (bool) $u->activo,
            'ultimo_ingreso' => $u->user?->last_login_at?->toIso8601String(),
        ];
    }

    private function validarUsuario(Request $request, ClienteUsuario $admin, ?ClienteUsuario $u): array
    {
        $req = $u ? 'sometimes' : 'required';
        // Únicos dentro del NIT sin distinguir mayúsculas (como el índice `lower(...)` de la base).
        $unico = fn (string $col) => function (string $attr, mixed $valor, \Closure $fail) use ($col, $admin, $u) {
            $existe = ClienteUsuario::where('cliente_id', $admin->cliente_id)->whereRaw("lower({$col}) = lower(?)", [(string) $valor])
                ->when($u, fn ($q) => $q->whereKeyNot($u->id))->exists();
            if ($existe) {
                $fail($col === 'usuario' ? 'Ese usuario ya existe en tu cuenta.' : 'Ese correo ya es de otro usuario de tu cuenta.');
            }
        };
        $d = $request->validate([
            'nombre' => [$req, 'string', 'max:120'],
            'carnet' => ['sometimes', 'nullable', 'string', 'max:20'],
            'usuario' => ['sometimes', 'nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/', $unico('usuario')],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', $unico('email')],
            'celular' => [$req, 'string', 'max:20', 'regex:/^\+?[\d\s-]{7,20}$/'],
            'cargo' => ['sometimes', 'nullable', 'string', 'max:80'],
            'area' => ['sometimes', 'nullable', 'string', 'max:80'],
            'es_admin' => ['sometimes', 'boolean'],
            'puede_credito' => ['sometimes', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
        ]);
        $usuario = array_key_exists('usuario', $d) ? $d['usuario'] : $u?->usuario;
        $email = array_key_exists('email', $d) ? $d['email'] : $u?->email;
        if (! $usuario && ! $email) {
            throw ValidationException::withMessages(['usuario' => 'Indica un usuario o un correo: es con lo que va a ingresar.']);
        }
        if (isset($d['carnet'])) {
            $d['nro_documento'] = $d['carnet'];
            $d['tipo_documento_codigo'] = 'CI';
        }
        unset($d['carnet']);

        return $d;
    }

    private function exigirAdmin(ClienteUsuario $cu): void
    {
        if (! $cu->es_admin) {
            abort(response()->json(['message' => 'Solo el administrador de la cuenta puede hacer esto.', 'codigo' => 'SOLO_ADMIN_CUENTA'], 403));
        }
    }

    private function exigirAdminCorporativo(Request $request): ClienteUsuario
    {
        $cu = $this->clienteUsuario($request);
        if ($cu->cliente->tipo_persona !== 'CORPORATIVO') {
            abort(response()->json(['message' => 'Los usuarios son de las cuentas corporativas.', 'codigo' => 'SOLO_CORPORATIVO'], 403));
        }
        $this->exigirAdmin($cu);

        return $cu;
    }
}
