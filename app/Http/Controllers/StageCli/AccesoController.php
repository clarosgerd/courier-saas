<?php

namespace App\Http\Controllers\StageCli;

use App\Models\Cliente;
use App\Models\ClienteUsuario;
use App\Models\OtpCodigo;
use App\Models\User;
use App\Support\Cli\CodigoAcceso;
use App\Support\Cli\LibretaCliente;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageCLI · CLI-01 Ingreso y CLI-02 Registro, sin contraseña: el cliente pide un código y lo recibe
 * por WhatsApp en el celular de su cuenta.
 *
 * - Persona: carnet (la llave del remitente) + celular.
 * - Corporativo: NIT + usuario o correo corporativo + celular (cada empleado autorizado entra con el
 *   suyo, bajo el mismo NIT).
 *
 * `POST /cli/acceso/codigo` responde igual exista o no la cuenta (no revela quién es cliente): la app
 * pasa a pedir el código con la `solicitud` que recibe. El código vale 5 minutos; se puede reenviar a
 * los 45 s; 3 intentos fallidos bloquean ese celular 15 minutos (429 `OTP_BLOQUEADO`).
 */
#[Group('CLI-01/02 Ingreso y registro', weight: 1)]
class AccesoController extends CliController
{
    public function __construct(private CodigoAcceso $codigos, private LibretaCliente $libreta) {}

    /**
     * Pedir el código de ingreso.
     *
     * @unauthenticated
     */
    public function codigo(Request $request): JsonResponse
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in(['PERSONA', 'CORPORATIVO'])],
            'carnet' => ['required_if:tipo,PERSONA', 'nullable', 'string', 'max:30'],
            'nit' => ['required_if:tipo,CORPORATIVO', 'nullable', 'string', 'max:20'],
            /** Usuario o correo corporativo del empleado (solo corporativo). */
            'usuario' => ['required_if:tipo,CORPORATIVO', 'nullable', 'string', 'max:255'],
            'celular' => ['required', 'string', 'max:20'],
        ]);
        $this->exigirPuedeEnviar($d['celular']);

        [$cliente, $cu, $nuevo] = $this->buscarCuenta($d);
        $solicitud = $cliente
            ? $this->codigos->emitir('INGRESO', $d['celular'], $cu?->id, $nuevo ? ['cliente_id' => $cliente->id, 'nuevo_usuario' => $nuevo] : null)->solicitud
            : (string) Str::uuid(); // sin cuenta: misma respuesta, el código nunca va a coincidir

        return $this->codigoEnviado($solicitud, $d['celular']);
    }

    /**
     * Ingresar con el código.
     *
     * @unauthenticated
     */
    public function ingresar(Request $request): JsonResponse
    {
        $d = $this->validarCodigo($request);
        $otp = $this->verificar($d, 'INGRESO');

        $cu = $otp->clienteUsuario ?? $this->crearPrimerUsuario($otp);
        if (! $cu->activo) {
            throw ValidationException::withMessages(['codigo' => 'Tu usuario está desactivado. Consultá con el administrador de tu cuenta.']);
        }

        return response()->json($this->sesion($cu, $d));
    }

    /**
     * Registrarse (paso 1): valida los datos y manda el código al celular.
     *
     * Persona: nombre, carnet y celular. Corporativo (el NIT es la llave de la cuenta): razón social,
     * NIT y los datos de quien la administra. Si el carnet o el NIT ya tienen cuenta: 409
     * `CUENTA_EXISTENTE` ("Ya tienes una cuenta. Ingresa").
     *
     * @unauthenticated
     */
    public function registro(Request $request): JsonResponse
    {
        $tipo = $request->input('tipo');
        $d = $request->validate([
            'tipo' => ['required', Rule::in(['PERSONA', 'CORPORATIVO'])],
            // Persona
            'nombre' => ['required_if:tipo,PERSONA', 'nullable', 'string', 'max:150'],
            /** Número de carnet (ej. 6543210 o 6543210 LP: cuentan los dígitos). */
            'carnet' => ['required_if:tipo,PERSONA', 'nullable', 'string', 'max:30', 'regex:/^\s*\d+/'],
            'complemento' => ['nullable', 'string', 'max:5'],
            /** CI (por defecto), PAS o CE. */
            'tipo_documento' => ['nullable', Rule::exists('tipo_documento', 'codigo')],
            // Corporativo
            'razon_social' => ['required_if:tipo,CORPORATIVO', 'nullable', 'string', 'max:200'],
            'nit' => ['required_if:tipo,CORPORATIVO', 'nullable', 'string', 'max:20'],
            'nombre_administrador' => ['required_if:tipo,CORPORATIVO', 'nullable', 'string', 'max:120'],
            'cargo' => ['nullable', 'string', 'max:80'],
            // Los dos
            'celular' => ['required', 'string', 'max:20', 'regex:/^\+?[\d\s-]{7,20}$/'],
            /** Correo; obligatorio (corporativo) para un cliente corporativo. */
            'email' => [Rule::requiredIf($tipo === 'CORPORATIVO'), 'nullable', 'email', 'max:255'],
            'ciudad_id' => ['nullable', 'integer', Rule::exists('ciudad', 'id')],
            /** Datos para la factura (si no vienen, los de la cuenta). */
            'factura' => ['nullable', 'array'],
            'factura.nit_ci' => ['nullable', 'string', 'max:20'],
            'factura.razon_social' => ['nullable', 'string', 'max:200'],
            'acepta_terminos' => ['accepted'],
            /** "Tu dirección de recojo" (opcional): queda como predeterminada de la libreta. */
            'direccion' => ['nullable', 'array'],
            ...($request->filled('direccion') ? LibretaCliente::reglas(true, false, 'direccion.') : []),
        ], ['carnet.regex' => 'El carnet tiene que empezar con su número.'], [
            'nombre_administrador' => 'nombre del administrador', 'acepta_terminos' => 'términos y condiciones',
            'direccion.ciudad_id' => 'ciudad', 'direccion.lat' => 'punto en el mapa', 'direccion.lng' => 'punto en el mapa',
        ]);
        $horario = validator($request->all(), []);
        $horario->after(fn ($v) => LibretaCliente::validarHorario($v, 'direccion.'));
        $horario->validate();
        $this->exigirSinCuenta($d);
        $this->exigirPuedeEnviar($d['celular']);

        $otp = $this->codigos->emitir('REGISTRO', $d['celular'], null, $d);

        return $this->codigoEnviado($otp->solicitud, $d['celular'], 'Te enviamos un código por WhatsApp para verificar tu celular.');
    }

    /**
     * Registrarse (paso 2): verificar el celular con el código y crear la cuenta.
     *
     * Según la empresa (ADM-02 `clientes.alta_persona` / `alta_corporativo`) la cuenta queda ACTIVA o
     * PENDIENTE de aprobación: con PENDIENTE la app muestra "Recibimos tu solicitud" y deja cotizar.
     *
     * @unauthenticated
     */
    public function verificarRegistro(Request $request): JsonResponse
    {
        $d = $this->validarCodigo($request);
        $otp = $this->verificar($d, 'REGISTRO');
        $datos = $otp->datos;
        $this->exigirSinCuenta($datos);

        $cu = DB::transaction(function () use ($datos) {
            $persona = $datos['tipo'] === 'PERSONA';
            $cliente = Cliente::create([
                'tipo_persona' => $persona ? 'NATURAL' : 'CORPORATIVO',
                'nombre' => $persona ? $datos['nombre'] : $datos['razon_social'],
                'razon_social' => $datos['factura']['razon_social'] ?? ($persona ? null : $datos['razon_social']),
                'tipo_documento_codigo' => $persona ? ($datos['tipo_documento'] ?? 'CI') : null,
                'nro_documento' => $persona ? self::digitos($datos['carnet']) : null,
                'complemento_doc' => $persona ? ($datos['complemento'] ?? null) : null,
                'nit' => $persona ? ($datos['factura']['nit_ci'] ?? null) : trim($datos['nit']),
                'email' => $datos['email'] ?? null,
                'celular' => $datos['celular'],
                'canal_alta' => 'WEB',
            ]);
            $cliente->update(['codigo' => 'CLI-'.str_pad((string) $cliente->id, 6, '0', STR_PAD_LEFT)]);

            $cu = ClienteUsuario::create([
                'cliente_id' => $cliente->id,
                'nombre' => $persona ? $datos['nombre'] : $datos['nombre_administrador'],
                'email' => $persona ? null : $datos['email'],
                'cargo' => $datos['cargo'] ?? null,
                'tipo_documento_codigo' => $persona ? ($datos['tipo_documento'] ?? 'CI') : null,
                'nro_documento' => $persona ? self::digitos($datos['carnet']) : null,
                'celular' => $datos['celular'],
                'ciudad_id' => $datos['ciudad_id'] ?? null,
                'es_admin' => true,
                'puede_credito' => true,
                'activo' => true,
            ]);
            $cliente->update(['user_id' => $this->usuarioDe($cu)->id]);
            if (! empty($datos['direccion'])) {
                $this->libreta->guardar($cliente, $cu, [...$datos['direccion'], 'predeterminada' => true, 'sirve_recojo' => true]);
            }

            return $cu;
        });

        return response()->json($this->sesion($cu->fresh('cliente'), $d), 201);
    }

    /** Mi sesión: usuario, cliente y estado de la cuenta. */
    public function me(Request $request): JsonResponse
    {
        return response()->json($this->perfil($this->clienteUsuario($request)));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    // ---- interno ------------------------------------------------------------------------------

    /**
     * La cuenta que corresponde a los datos de ingreso: [cliente, usuario, datos de usuario nuevo].
     * Un cliente dado de alta en mostrador o por StageADMIN todavía no tiene usuarios del portal: su
     * primer ingreso (con el celular, y en corporativo el correo, de la ficha) crea el administrador.
     *
     * @return array{0: Cliente|null, 1: ClienteUsuario|null, 2: array<string, mixed>|null}
     */
    private function buscarCuenta(array $d): array
    {
        $celular = CodigoAcceso::normalizar($d['celular']);
        $persona = $d['tipo'] === 'PERSONA';
        $digitos = $persona ? self::digitos((string) $d['carnet']) : null;
        if ($persona && ! $digitos) {
            return [null, null, null];
        }
        $cliente = $persona
            ? Cliente::where('tipo_persona', 'NATURAL')->whereRaw("substring(nro_documento from '^[0-9]+') = ?", [$digitos])->first()
            : Cliente::where('tipo_persona', 'CORPORATIVO')->where('nit', trim((string) $d['nit']))->first();
        if (! $cliente) {
            return [null, null, null];
        }

        $usuarios = $cliente->clienteUsuarios()->get();
        $usuario = mb_strtolower(trim((string) ($d['usuario'] ?? '')));
        $cu = $usuarios->first(fn (ClienteUsuario $u) => $u->activo && $u->celular && CodigoAcceso::normalizar($u->celular) === $celular
            && ($persona || mb_strtolower((string) $u->usuario) === $usuario || mb_strtolower((string) $u->email) === $usuario));
        if ($cu) {
            return [$cliente, $cu, null];
        }

        $primerIngreso = $usuarios->isEmpty() && $cliente->celular && CodigoAcceso::normalizar($cliente->celular) === $celular
            && ($persona || ($cliente->email && mb_strtolower($cliente->email) === $usuario));

        return $primerIngreso ? [$cliente, null, ['email' => $persona ? null : $cliente->email]] : [null, null, null];
    }

    private function crearPrimerUsuario(OtpCodigo $otp): ClienteUsuario
    {
        $cliente = Cliente::findOrFail($otp->datos['cliente_id'] ?? 0);

        return DB::transaction(function () use ($cliente, $otp) {
            $cu = ClienteUsuario::create([
                'cliente_id' => $cliente->id,
                'nombre' => $cliente->nombre,
                'email' => $otp->datos['nuevo_usuario']['email'] ?? null,
                'tipo_documento_codigo' => $cliente->tipo_documento_codigo,
                'nro_documento' => $cliente->nro_documento,
                'celular' => $cliente->celular,
                'es_admin' => true,
                'puede_credito' => true,
                'activo' => true,
            ]);
            $user = $this->usuarioDe($cu);
            if (! $cliente->user_id) {
                $cliente->update(['user_id' => $user->id]);
            }

            return $cu->load('cliente');
        });
    }

    /** El `users` del usuario del portal (lo crea la primera vez: rol cliente, sin contraseña usable). */
    private function usuarioDe(ClienteUsuario $cu): User
    {
        if ($cu->user_id && $user = User::find($cu->user_id)) {
            return $user;
        }
        $user = User::create([
            'name' => $cu->nombre,
            'email' => 'cli-'.Str::uuid().'@portal.invalid', // los del portal entran con código, no con correo y contraseña
            'password' => Str::random(40),
            'role' => 'cliente',
        ]);
        $cu->update(['user_id' => $user->id]);

        return $user;
    }

    private function sesion(ClienteUsuario $cu, array $d): array
    {
        $user = $this->usuarioDe($cu);
        $vence = ($d['recordar'] ?? false) ? now()->addDays(60) : now()->addHours(12);
        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        return [
            'token' => $user->createToken('cli:'.($d['equipo'] ?? 'web'), ['*'], $vence)->plainTextToken,
            'expira_en' => $vence->toIso8601String(),
            ...$this->perfil($cu->loadMissing('cliente')),
        ];
    }

    private function perfil(ClienteUsuario $cu): array
    {
        $c = $cu->cliente;

        return [
            'usuario' => [
                'id' => $cu->id, 'nombre' => $cu->nombre, 'usuario' => $cu->usuario, 'email' => $cu->email,
                'celular' => $cu->celular, 'cargo' => $cu->cargo, 'area' => $cu->area,
                'es_admin' => (bool) $cu->es_admin, 'puede_credito' => (bool) $cu->puede_credito,
            ],
            'cliente' => [
                'id' => $c->id, 'codigo' => $c->codigo, 'tipo_persona' => $c->tipo_persona, 'nombre' => $c->nombre,
                'razon_social' => $c->razon_social, 'nit' => $c->nit,
                'documento' => $c->nro_documento ? ['tipo' => $c->tipo_documento_codigo, 'numero' => $c->nro_documento, 'complemento' => $c->complemento_doc] : null,
                'email' => $c->email, 'celular' => $c->celular, 'modalidad_pago' => $c->modalidad_pago,
                /** ACTIVO; PENDIENTE (esperando aprobación), RECHAZADO (ver `motivo_rechazo`), BLOQUEADO o INACTIVO. */
                'estado' => $c->estado,
                'motivo_rechazo' => $c->estado === 'RECHAZADO' ? $c->motivo_rechazo : null,
            ],
            /** COMPLETO, o LIMITADO mientras la cuenta no está activa (solo perfil y cotizador). */
            'acceso' => $c->estado === 'ACTIVO' ? 'COMPLETO' : 'LIMITADO',
        ];
    }

    private function validarCodigo(Request $request): array
    {
        return $request->validate([
            /** La `solicitud` que devolvió el pedido del código. */
            'solicitud' => ['required', 'string', 'max:64'],
            'codigo' => ['required', 'string', 'size:6'],
            /** "Recordarme en este equipo": la sesión dura 60 días (si no, 12 horas). */
            'recordar' => ['sometimes', 'boolean'],
            /** Nombre del equipo o app, para la lista de sesiones activas. */
            'equipo' => ['sometimes', 'string', 'max:60'],
        ]);
    }

    private function verificar(array $d, string $proposito): OtpCodigo
    {
        [$otp, $error, $quedan] = $this->codigos->verificar($d['solicitud'], $d['codigo'], $proposito);
        if ($error === 'BLOQUEADO') {
            abort(response()->json(['message' => 'Demasiados intentos. Prueba de nuevo en '.CodigoAcceso::BLOQUEO_MIN.' minutos.', 'codigo' => 'OTP_BLOQUEADO'], 429));
        }
        if ($error) {
            throw ValidationException::withMessages(['codigo' => match ($error) {
                'INCORRECTO' => 'Código incorrecto. Te '.($quedan === 1 ? 'queda 1 intento' : "quedan {$quedan} intentos").'.',
                'VENCIDO' => 'El código venció. Pide uno nuevo.',
                default => 'Código incorrecto. Pide uno nuevo.',
            }]);
        }

        return $otp;
    }

    private function exigirPuedeEnviar(string $celular): void
    {
        if ($this->codigos->bloqueadoHasta($celular)) {
            abort(response()->json(['message' => 'Demasiados intentos. Prueba de nuevo en '.CodigoAcceso::BLOQUEO_MIN.' minutos.', 'codigo' => 'OTP_BLOQUEADO'], 429));
        }
        if ($espera = $this->codigos->esperaReenvio($celular)) {
            abort(response()->json(['message' => "Espera {$espera} segundos para pedir otro código.", 'codigo' => 'REENVIO_PRONTO', 'reenviar_en' => $espera], 429));
        }
    }

    private function exigirSinCuenta(array $d): void
    {
        $existe = $d['tipo'] === 'PERSONA'
            ? Cliente::where('tipo_persona', 'NATURAL')->whereRaw("substring(nro_documento from '^[0-9]+') = ?", [self::digitos($d['carnet'])])->exists()
            : Cliente::where('tipo_persona', 'CORPORATIVO')->where('nit', trim($d['nit']))->exists();
        if ($existe) {
            abort(response()->json([
                'message' => $d['tipo'] === 'PERSONA' ? 'Ya tienes una cuenta con ese carnet. Ingresa.' : 'Este NIT ya tiene una cuenta. Pedile a su administrador que te invite o ingresa.',
                'codigo' => 'CUENTA_EXISTENTE',
            ], 409));
        }
    }

    private function codigoEnviado(string $solicitud, string $celular, string $mensaje = 'Si los datos corresponden a una cuenta, te enviamos un código por WhatsApp.'): JsonResponse
    {
        return response()->json([
            'message' => $mensaje,
            'solicitud' => $solicitud,
            /** Celular enmascarado, para "Te enviamos un código por WhatsApp al +591 7•••• 4521". */
            'enviado_a' => CodigoAcceso::enmascarar($celular),
            'reenviar_en' => CodigoAcceso::REENVIO_SEG,
            'vence_en' => CodigoAcceso::VIGENCIA_MIN * 60,
        ]);
    }

    /** Los dígitos del número de carnet ("6543210 LP" → "6543210"). */
    private static function digitos(string $carnet): string
    {
        return preg_match('/^\s*(\d+)/', $carnet, $m) ? $m[1] : '';
    }
}
