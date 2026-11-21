<?php

namespace App\Http\Controllers;

use App\Actions\RegistrarCambioEntregaAction;
use App\Models\EnlaceDestinatario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Autogestión del destinatario (fase 8 de STAGE-CARGO) -- público, sin
 * Sanctum: la identidad la da el token del `enlace_destinatario` (enviado
 * por WhatsApp al celular real del destinatario), no una sesión. Mismo
 * criterio de privacidad que `PublicController::tracking()`.
 *
 * Solo expone `FECHA`/`INSTRUCCION` -- `fn_valida_cambio_destinatario()`
 * exige `verificado_otp=true` para `DIRECCION`/`RETIRO_SUCURSAL`/
 * `AUTORIZADO` (salvo canal CALLCENTER), y este backend no tiene ningún
 * proveedor de OTP real todavía (no hay envío/verificación de código en
 * ningún lado del proyecto) -- aceptar un `verificado_otp` que mande el
 * propio cliente público sería inventar una verificación falsa, un hueco de
 * seguridad real, no una regla de negocio para duplicar. Esos 3 tipos
 * quedan solo para `GuiaController::registrarCambioEntrega()` (canal
 * CALLCENTER, agente interno autenticado que ya verificó la identidad por
 * teléfono).
 */
class DestinatarioController extends Controller
{
    public function show(string $token): JsonResponse
    {
        $enlace = EnlaceDestinatario::resolverToken($token);
        if (! $enlace) {
            return response()->json(['message' => 'Este enlace no es válido o ya venció.'], 404);
        }

        $guia = $enlace->guia->loadMissing('servicio', 'eventos');
        $servicio = $guia->servicio;

        return response()->json([
            'data' => [
                'numero' => $guia->numero,
                'estado' => $guia->estado,
                'recipient_name' => $guia->destinatario['nombre'] ?? null,
                'fecha_estimada' => $guia->fecha_estimada,
                'puede_pedir_cambios' => $guia->permite_cambios_destinatario && ! in_array($guia->estado, ['RUT', 'ENT', 'DEV', 'ANU'], true),
                'permite_cambio_fecha' => $servicio?->permite_cambio_fecha ?? true,
                'max_dias_reprogramar' => $servicio?->max_dias_reprogramar,
                'events' => $guia->eventos->map(fn ($e) => ['estado' => $e->estado, 'ocurrido_en' => $e->ocurrido_en]),
            ],
        ]);
    }

    public function store(Request $request, string $token, RegistrarCambioEntregaAction $action): JsonResponse
    {
        $enlace = EnlaceDestinatario::resolverToken($token);
        if (! $enlace) {
            return response()->json(['message' => 'Este enlace no es válido o ya venció.'], 404);
        }

        $data = $request->validate([
            'tipo' => ['required', Rule::in(['FECHA', 'INSTRUCCION'])],
            'nueva_fecha' => ['required_if:tipo,FECHA', 'date'],
            'instrucciones' => ['nullable', 'string'],
            'audio_url' => ['nullable', 'string'],
            'canal' => ['nullable', Rule::in(['WEB', 'WHATSAPP'])],
        ], [
            'tipo.in' => 'Para cambios de dirección, retiro en sucursal o autorizar a otra persona, comunicate con el call center.',
        ]);

        if ($data['tipo'] === 'INSTRUCCION' && empty($data['instrucciones']) && empty($data['audio_url'])) {
            throw ValidationException::withMessages(['instrucciones' => ['Escribí la instrucción o mandá un audio.']]);
        }

        $cambio = $action->handle($enlace->guia, [
            'tipo' => $data['tipo'],
            'nueva_fecha' => $data['nueva_fecha'] ?? null,
            'instrucciones' => $data['instrucciones'] ?? null,
            'audio_url' => $data['audio_url'] ?? null,
        ], $data['canal'] ?? 'WEB');

        return response()->json(['data' => $cambio], 201);
    }
}
