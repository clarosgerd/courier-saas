<?php

namespace App\Http\Controllers;

use App\Models\CobroQr;
use App\Models\EnlaceDestinatario;
use App\Models\SolicitudCambioEntrega;
use App\Support\Destinatario\AutogestionDestinatario;
use App\Support\Pagos\CobrosQr;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Autogestión del destinatario (DST-02 a DST-08) -- público, sin Sanctum: la identidad la da el token
 * del `enlace_destinatario` (enviado por WhatsApp al celular real del destinatario), no una sesión.
 *
 * - Cambiar la fecha o dejar instrucciones: directo.
 * - Cambiar el lugar (otra dirección o retiro en sucursal) o autorizar a otra persona: primero
 *   `POST verificacion` (código por WhatsApp al celular del enlace) y `POST verificacion/confirmar`
 *   (y los 3 últimos dígitos del CI si el envío es asegurado). Sin eso: 403 `VERIFICACION_REQUERIDA`.
 * - Si la dirección nueva tiene recargo, el cambio queda PENDIENTE_PAGO con un QR (DST-07).
 * - Entregado: calificar (DST-08).
 *
 * Errores con `codigo` para que la app reaccione: CAMBIOS_CERRADOS, VERIFICACION_REQUERIDA,
 * FECHA_NO_DISPONIBLE, FUERA_DE_COBERTURA, OTRA_CIUDAD, OTP_INCORRECTO (con `intentos_restantes`),
 * OTP_VENCIDO, OTP_INVALIDO, OTP_REENVIO (429, con `segundos`), OTP_BLOQUEADO (429), CI_INCORRECTO,
 * SIN_RECARGO, AUN_NO_ENTREGADA, YA_CALIFICADA (409). Las reglas de la base (remitente que no permite
 * cambios, servicio) responden 422 `REGLA_DE_NEGOCIO`.
 */
#[Group('DST Destinatario', weight: 1)]
class DestinatarioController extends Controller
{
    public function __construct(private AutogestionDestinatario $autogestion) {}

    /**
     * DST-02 Seguimiento del destinatario.
     *
     * @unauthenticated
     */
    public function show(string $token): JsonResponse
    {
        return response()->json(['data' => $this->autogestion->estado($this->enlace($token))]);
    }

    /**
     * DST-05 Sucursales donde retirar (ciudad de destino).
     *
     * @unauthenticated
     */
    public function sucursales(string $token): JsonResponse
    {
        return response()->json(['data' => $this->autogestion->sucursales($this->enlace($token)->guia)]);
    }

    /**
     * DST-03 Pedir el código de verificación (llega por WhatsApp al celular del enlace).
     *
     * @unauthenticated
     */
    public function pedirCodigo(string $token): JsonResponse
    {
        return response()->json(['data' => $this->autogestion->pedirCodigo($this->enlace($token))], 201);
    }

    /**
     * DST-03 Confirmar el código (y el CI en envíos asegurados). Vale 30 minutos.
     *
     * @unauthenticated
     */
    public function verificar(Request $request, string $token): JsonResponse
    {
        $d = $request->validate([
            'solicitud' => ['required', 'string', 'max:36'],
            'codigo' => ['required', 'string', 'regex:/^\d{6}$/'],
            /** Últimos 3 dígitos del CI (solo envíos asegurados). */
            'ci_ultimos' => ['nullable', 'string', 'regex:/^\d{3}$/'],
        ]);

        return response()->json(['data' => $this->autogestion->verificar($this->enlace($token), $d['solicitud'], $d['codigo'], $d['ci_ultimos'] ?? null)]);
    }

    /**
     * DST-04/05/06 Pedir un cambio de la entrega.
     *
     * Devuelve el resumen "antes → ahora" (DST-07), el estado y, si hay recargo, el QR para pagarlo.
     *
     * @unauthenticated
     */
    public function store(Request $request, string $token): JsonResponse
    {
        $enlace = $this->enlace($token);
        $d = $request->validate([
            /** FECHA, DIRECCION, RETIRO_SUCURSAL, AUTORIZADO o INSTRUCCION. */
            'tipo' => ['required', Rule::in(['FECHA', 'DIRECCION', 'RETIRO_SUCURSAL', 'AUTORIZADO', 'INSTRUCCION'])],
            // FECHA (una de `fechas_disponibles`)
            'nueva_fecha' => ['required_if:tipo,FECHA', 'nullable', 'date_format:Y-m-d'],
            /** MANANA (08–13) o TARDE (14–19). */
            'franja' => ['nullable', Rule::in(array_keys(AutogestionDestinatario::FRANJAS))],
            // DIRECCION (misma ciudad)
            'calle' => ['required_if:tipo,DIRECCION', 'nullable', 'string', 'max:150'],
            'numero' => ['nullable', 'string', 'max:20'],
            'referencia' => ['required_if:tipo,DIRECCION', 'nullable', 'string', 'max:255'],
            'zona_barrio' => ['nullable', 'string', 'max:100'],
            'lat' => ['required_if:tipo,DIRECCION', 'nullable', 'numeric', 'between:-90,90'],
            'lng' => ['required_if:tipo,DIRECCION', 'nullable', 'numeric', 'between:-180,180'],
            // RETIRO_SUCURSAL
            'sucursal_id' => ['required_if:tipo,RETIRO_SUCURSAL', 'nullable', 'integer'],
            // AUTORIZADO
            'nombre' => ['required_if:tipo,AUTORIZADO', 'nullable', 'string', 'max:150'],
            'documento' => ['required_if:tipo,AUTORIZADO', 'nullable', 'string', 'max:20'],
            /** FAMILIAR, VECINO, PORTERO, COMPANERO_TRABAJO u OTRO. */
            'relacion' => ['required_if:tipo,AUTORIZADO', 'nullable', Rule::in(AutogestionDestinatario::RELACIONES)],
            'celular' => ['nullable', 'string', 'max:20'],
            // INSTRUCCION (y nota de voz opcional en DIRECCION)
            'instrucciones' => ['nullable', 'string', 'max:200'],
            'audio_url' => ['nullable', 'string', 'max:500'],
            'canal' => ['nullable', Rule::in(['WEB', 'WHATSAPP'])],
        ], [], ['nueva_fecha' => 'fecha', 'relacion' => 'parentesco o relación', 'sucursal_id' => 'sucursal']);

        if ($d['tipo'] === 'INSTRUCCION' && empty($d['instrucciones']) && empty($d['audio_url'])) {
            throw ValidationException::withMessages(['instrucciones' => ['Escribí la instrucción o mandá un audio.']]);
        }

        $r = DB::transaction(fn () => $this->autogestion->cambiar($enlace, $d, $d['canal'] ?? 'WEB'));

        return response()->json(['data' => $r], 201);
    }

    /**
     * DST-07 Estado del pago del recargo ("Esperando pago…" → "Pago recibido").
     *
     * @unauthenticated
     */
    public function pago(string $token, int $cambio): JsonResponse
    {
        return response()->json(['data' => $this->autogestion->pago($this->cambio($token, $cambio))]);
    }

    /**
     * DST-07 Generar otro QR (el anterior venció).
     *
     * @unauthenticated
     */
    public function nuevoQr(string $token, int $cambio): JsonResponse
    {
        return response()->json(['data' => $this->autogestion->nuevoQr($this->cambio($token, $cambio))], 201);
    }

    /**
     * Solo con el proveedor simulado (desarrollo y pruebas): da por pagado el QR del recargo.
     *
     * @unauthenticated
     */
    public function simularPago(string $token, int $cambio, CobrosQr $cobros): JsonResponse
    {
        abort_unless(config('services.qr.driver') === 'simulado' && ! app()->isProduction(), 404);
        $c = $this->cambio($token, $cambio);
        $cobro = CobroQr::where('solicitud_cambio_id', $c->id)->where('estado', 'ESPERANDO')->latest('id')->first();
        if (! $cobro) {
            throw ValidationException::withMessages(['cambio' => 'No hay un QR esperando pago.']);
        }
        $cobros->confirmar($cobro, 'SIM-'.strtoupper(substr(str_replace('-', '', $cobro->codigo), 0, 10)));

        return response()->json(['data' => $this->autogestion->pago($c)]);
    }

    /**
     * DST-08 Calificar la entrega (una vez, después de recibir).
     *
     * Con 1 o 2 estrellas responde `sugerir_reclamo: true`.
     *
     * @unauthenticated
     */
    public function calificar(Request $request, string $token): JsonResponse
    {
        $enlace = $this->enlace($token);
        $d = $request->validate([
            'estrellas' => ['required', 'integer', 'between:1,5'],
            /** Chips: PUNTUAL, AMABLE, BUEN_ESTADO / LLEGO_TARDE, PAQUETE_DANADO, NO_AVISARON. */
            'etiquetas' => ['nullable', 'array', 'max:6'],
            'etiquetas.*' => [Rule::in([...AutogestionDestinatario::ETIQUETAS_BUENAS, ...AutogestionDestinatario::ETIQUETAS_MALAS])],
            'comentario' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->autogestion->calificar($enlace->guia, $d)], 201);
    }

    private function enlace(string $token): EnlaceDestinatario
    {
        return EnlaceDestinatario::resolverToken($token)
            ?? abort(response()->json(['message' => 'Este enlace no es válido o ya venció.', 'codigo' => 'ENLACE_INVALIDO'], 404));
    }

    private function cambio(string $token, int $id): SolicitudCambioEntrega
    {
        return SolicitudCambioEntrega::where('guia_id', $this->enlace($token)->guia_id)->findOrFail($id);
    }
}
