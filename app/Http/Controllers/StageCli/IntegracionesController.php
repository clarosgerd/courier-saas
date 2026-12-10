<?php

namespace App\Http\Controllers\StageCli;

use App\Models\Cliente;
use App\Models\ClienteUsuario;
use App\Models\User;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * StageCLI · CLI-18 pestaña Integraciones (F2): API keys y URL de webhook, solo para el administrador
 * de la cuenta.
 *
 * Las keys son de la "cuenta API" del cliente (un usuario técnico con rol `merchant`, `cliente.user_id`),
 * no de una persona: siguen funcionando aunque se desactive al empleado que las creó. Con una key se
 * usa la API de comercios (`/api/merchant/*`: crear envíos, carga masiva, estado de cuenta). El webhook
 * recibe un POST en cada cambio de estado de sus guías (`guia.status_updated`).
 */
#[Group('CLI-18 Perfil', weight: 18)]
class IntegracionesController extends CliController
{
    public function show(Request $request): JsonResponse
    {
        $cliente = $this->exigirAdmin($request);

        return response()->json(['data' => $this->datos($cliente)]);
    }

    /** Nueva API key: el token completo se muestra solo esta vez (después, solo su prefijo). */
    #[BodyParameter('nombre', type: 'string', description: 'Para reconocerla (ej. "Tienda Shopify").', required: true)]
    public function crearKey(Request $request): JsonResponse
    {
        $cliente = $this->exigirAdmin($request);
        $d = $request->validate(['nombre' => ['required', 'string', 'max:60']]);
        $cuenta = $this->cuentaApi($cliente);
        if ($cuenta->tokens()->count() >= 10) {
            throw ValidationException::withMessages(['nombre' => 'Hasta 10 API keys: revoca alguna que no uses.']);
        }

        $nuevo = $cuenta->createToken('apikey:'.$d['nombre']);
        $prefijo = substr(Str::after($nuevo->plainTextToken, '|'), 0, 8);
        $nuevo->accessToken->forceFill(['name' => "apikey:{$d['nombre']}:{$prefijo}"])->save();

        return response()->json(['data' => [
            ...$this->keyJson($nuevo->accessToken->fresh()),
            /** Solo ahora: guardala, no se vuelve a mostrar. Va como `Authorization: Bearer {token}`. */
            'token' => $nuevo->plainTextToken,
        ]], 201);
    }

    public function revocarKey(Request $request, int $key): JsonResponse
    {
        $cliente = $this->exigirAdmin($request);
        $cuenta = $this->cuentaApi($cliente, crear: false);
        abort_unless($cuenta, 404);
        $cuenta->tokens()->findOrFail($key)->delete();

        return response()->json(['message' => 'API key revocada.']);
    }

    /** La URL que recibe los cambios de estado de las guías (vacía = sin webhook). */
    #[BodyParameter('url', type: 'string|null', description: 'https://… (null para quitarlo).', required: true)]
    public function webhook(Request $request): JsonResponse
    {
        $cliente = $this->exigirAdmin($request);
        $d = $request->validate(['url' => ['present', 'nullable', 'url:https,http', 'max:500']]);
        $this->cuentaApi($cliente)->update(['webhook_url' => $d['url']]);

        return response()->json(['data' => $this->datos($cliente->fresh())]);
    }

    /** "Probar": manda un evento de prueba al webhook y devuelve qué respondió. */
    public function probarWebhook(Request $request): JsonResponse
    {
        $cliente = $this->exigirAdmin($request);
        $url = $this->cuentaApi($cliente, crear: false)?->webhook_url;
        if (! $url) {
            throw ValidationException::withMessages(['url' => 'Primero configura la URL del webhook.']);
        }
        try {
            $r = Http::timeout(10)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
                ->post($url, ['event' => 'webhook.test', 'cliente' => $cliente->codigo, 'enviado_en' => now()->toIso8601String()]);
            $ok = $r->successful();
            $detalle = "HTTP {$r->status()}";
        } catch (\Throwable $e) {
            $ok = false;
            $detalle = Str::limit($e->getMessage(), 200);
        }

        return response()->json(['data' => ['ok' => $ok, 'detalle' => $detalle]]);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function datos(Cliente $cliente): array
    {
        $cuenta = $this->cuentaApi($cliente, crear: false);

        return [
            'api_keys' => $cuenta ? $cuenta->tokens()->orderByDesc('id')->get()->map(fn ($t) => $this->keyJson($t))->values() : [],
            'webhook_url' => $cuenta?->webhook_url,
            /** Base de la API de comercios para las integraciones. */
            'api_base' => url('/api/merchant'),
        ];
    }

    private function keyJson(PersonalAccessToken $t): array
    {
        $partes = explode(':', $t->name, 3);

        return [
            'id' => $t->id,
            'nombre' => $partes[1] ?? $t->name,
            /** Los primeros caracteres de la key, para reconocerla. */
            'prefijo' => isset($partes[2]) ? "{$t->id}|{$partes[2]}…" : null,
            'creada_en' => $t->created_at?->toIso8601String(),
            'ultimo_uso' => $t->last_used_at?->toIso8601String(),
        ];
    }

    /**
     * La cuenta API del cliente: el usuario técnico (rol merchant) de `cliente.user_id`. Si todavía
     * apunta al usuario de una persona (el que se registró), se crea la cuenta técnica y pasa a ser esa.
     */
    private function cuentaApi(Cliente $cliente, bool $crear = true): ?User
    {
        $actual = $cliente->user_id ? User::find($cliente->user_id) : null;
        if ($actual?->role === 'merchant') {
            return $actual;
        }
        if (! $crear) {
            return null;
        }

        return DB::transaction(function () use ($cliente) {
            $cuenta = User::create([
                'name' => 'API · '.Str::limit($cliente->razon_social ?: $cliente->nombre, 80, ''),
                'email' => 'api-'.Str::uuid().'@portal.invalid', // entra solo con sus API keys
                'password' => Str::random(40), 'role' => 'merchant',
            ]);
            $cliente->update(['user_id' => $cuenta->id]);

            return $cuenta;
        });
    }

    private function exigirAdmin(Request $request): Cliente
    {
        /** @var ClienteUsuario $cu */
        $cu = $this->clienteUsuario($request);
        if (! $cu->es_admin) {
            abort(response()->json(['message' => 'Solo el administrador de la cuenta gestiona las integraciones.', 'codigo' => 'SOLO_ADMIN_CUENTA'], 403));
        }

        return $cu->cliente;
    }
}
