<?php

namespace App\Http\Controllers;

use App\Actions\CreateGuiaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Actions\RegistrarCambioEntregaAction;
use App\Jobs\SendWhatsAppEnlace;
use App\Models\Dispositivo;
use App\Models\EnlaceDestinatario;
use App\Models\Guia;
use App\Models\RangoNumeracion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Fase 2b del plan de migración a STAGE-CARGO -- reemplaza ShipmentController. */
class GuiaController extends Controller
{
    public function index(): View
    {
        $guias = Guia::with('courier', 'ciudadOrigen', 'ciudadDestino')->latest()->get();

        return view('shipments.index', ['guias' => $guias]);
    }

    public function apiIndex(): JsonResponse
    {
        $guias = Guia::with('courier:id,name', 'ciudadOrigen:id,nombre', 'ciudadDestino:id,nombre')->latest()->get();

        return response()->json(['data' => $guias]);
    }

    public function apiStore(Request $request, CreateGuiaAction $action): JsonResponse
    {
        $data = $request->validate([
            'sender_name' => ['required', 'string'],
            'sender_phone' => ['required', 'string'],
            'sender_address' => ['required', 'string'],
            'cliente_id' => ['nullable', 'integer', 'exists:cliente,id'],
            'merchant_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', 'merchant')],
            'recipient_name' => ['required', 'string'],
            'recipient_phone' => ['required', 'string'],
            'recipient_address' => ['required', 'string'],
            'origin_city' => ['required', 'string'],
            'destination_city' => ['required', 'string'],
            'weight_kg' => ['nullable', 'numeric', 'min:0'],
            'length_cm' => ['nullable', 'numeric', 'min:0'],
            'width_cm' => ['nullable', 'numeric', 'min:0'],
            'height_cm' => ['nullable', 'numeric', 'min:0'],
            // MSG-14: número que el celular del mensajero le dio a la guía sin conexión (de su rango).
            'numero' => ['nullable', 'integer', 'min:1', 'max:999999999999'],
            // Varias piezas (bultos): si viene, reemplaza a weight_kg/length_cm/width_cm/height_cm.
            'piezas' => ['nullable', 'array', 'list', 'min:1', 'max:'.CreateGuiaAction::MAX_PIEZAS],
            'piezas.*' => ['array'],
            'piezas.*.peso_kg' => ['nullable', 'numeric', 'min:0'],
            'piezas.*.largo_cm' => ['nullable', 'numeric', 'min:0'],
            'piezas.*.ancho_cm' => ['nullable', 'numeric', 'min:0'],
            'piezas.*.alto_cm' => ['nullable', 'numeric', 'min:0'],
            'piezas.*.descripcion' => ['nullable', 'string', 'max:200'],
            'piezas.*.tipo_embalaje' => ['nullable', 'string', 'exists:tipo_embalaje,codigo'],
            'payment_type' => ['nullable', 'in:cod,prepaid'],
            'cod_amount' => ['nullable', 'numeric', 'min:0'],
            'courier_id' => ['nullable', 'integer', 'exists:users,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'seguro' => ['nullable', 'array'],
            'seguro.categoria' => ['required_with:seguro', 'in:ELECTRONICO,FRAGIL,GENERAL'],
            'seguro.valor_asegurado' => ['required_with:seguro', 'numeric', 'min:0.01'],
            'seguro.contenido' => ['required_with:seguro', 'string'],
            'seguro.aseguradora' => ['nullable', 'string'],
            'seguro.nro_certificado' => ['nullable', 'string'],
            'seguro.items' => ['required_if:seguro.categoria,ELECTRONICO', 'array'],
            'seguro.items.*.articulo' => ['required', 'string'],
            'seguro.items.*.marca' => ['nullable', 'string'],
            'seguro.items.*.modelo' => ['required', 'string'],
            'seguro.items.*.serie_imei' => ['required', 'string'],
            'seguro.items.*.estado' => ['required', 'in:NUEVO,USADO,REACONDICIONADO'],
            'seguro.items.*.cantidad' => ['nullable', 'integer', 'min:1'],
            'seguro.items.*.valor_unitario' => ['required', 'numeric', 'min:0.01'],
        ]);

        // Ventanilla: el cliente trae el paquete, ya está en la sucursal (MOSTRADOR → REC).
        // Celular del mensajero (X-Dispositivo aprobado, ver EnsureDispositivoAprobado): la registra
        // en el recojo con el paquete en la mano (APP → REC), con su número si la numeró sin conexión.
        $dispositivo = $request->hasHeader('X-Dispositivo')
            ? Dispositivo::where('identificador', (string) $request->header('X-Dispositivo'))->where('user_id', $request->user()->id)->where('estado', 'ACTIVO')->first()
            : null;
        if (! empty($data['numero'])) {
            if (! $dispositivo) {
                throw ValidationException::withMessages(['numero' => 'Solo el celular aprobado de un mensajero trae su propio número de guía.']);
            }
            RangoNumeracion::usarNumeroDeDispositivo($dispositivo->id, (int) $data['numero']);
        }
        $guia = $action->handle([...$data, 'canal' => $dispositivo ? 'APP' : 'MOSTRADOR', 'recogida' => true]);

        return response()->json(['data' => $guia->load(['piezas' => fn ($q) => $q->orderBy('nro_pieza')])], 201);
    }

    /** Historial de tracking de la guía -- lo que ve el cliente/comercio rastreando su envío. */
    public function apiEvents(Guia $guia): JsonResponse
    {
        return response()->json([
            'data' => $guia->eventos()->with('user:id,name')->get(['id', 'guia_id', 'pieza_id', 'estado', 'descripcion', 'ocurrido_en', 'user_id']),
        ]);
    }

    /**
     * Etiqueta PDF (T21) -- generada en cola (GenerateGuiaLabel) al crear la
     * guía. 202 mientras todavía no está lista en vez de 404: la guía existe,
     * el PDF solo está en camino.
     */
    public function label(Guia $guia): JsonResponse|Response
    {
        if (! $guia->label_path || ! Storage::disk('local')->exists($guia->label_path)) {
            return response()->json(['message' => 'La etiqueta todavía se está generando.'], 202);
        }

        return response(Storage::disk('local')->get($guia->label_path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.basename($guia->label_path).'"',
        ]);
    }

    /**
     * T45 del plan -- lo que la app del mensajero manda offline-first al
     * recuperar señal (cambio de estado + POD + GPS), envuelto en
     * Idempotency-Key (middleware 'idempotent' en la ruta).
     */
    public function recordEvent(Request $request, Guia $guia, RecordGuiaEventoAction $action): JsonResponse
    {
        $user = Auth::user();
        if ($user->role === 'mensajero' && $guia->courier_id !== $user->id) {
            throw ValidationException::withMessages([
                'guia' => ['Esta guía no está asignada a este mensajero.'],
            ]);
        }

        $data = $request->validate([
            'estado' => ['required', 'exists:estado_tracking,codigo'],
            'note' => ['nullable', 'string'],
            'pod_photo_url' => ['nullable', 'string'],
            'signature_url' => ['nullable', 'string'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        return response()->json(['data' => $action->handle($guia, $data)]);
    }

    /**
     * Genera un enlace de autogestión nuevo para la guía (fase 8) -- el
     * token en claro solo sale UNA vez, en esta respuesta (igual criterio
     * que `IdempotencyKey`/`webhook_token`, nunca se guarda en claro). Lo
     * manda por WhatsApp en cola (`SendWhatsAppEnlace`, Meta Cloud API --
     * `WHATSAPP_DRIVER=log` por defecto si no hay credenciales reales
     * configuradas). El link apunta al propio endpoint de la API
     * (`/api/destinatario/{token}`, JSON) -- todavía no existe una página
     * bonita para el destinatario, eso depende del frontend que se elija.
     */
    public function enlaceDestinatario(Request $request, Guia $guia): JsonResponse
    {
        $data = $request->validate(['celular' => ['required', 'string']]);

        [$enlace, $token] = EnlaceDestinatario::generarPara($guia, $data['celular']);
        SendWhatsAppEnlace::dispatch($data['celular'], (string) $guia->numero, url("/api/destinatario/{$token}"));

        return response()->json(['data' => ['id' => $enlace->id, 'expira_en' => $enlace->expira_en, 'token' => $token]], 201);
    }

    /**
     * Registro manual de un cambio de entrega por un agente (fase 8) --
     * canal CALLCENTER siempre, el único que `fn_valida_cambio_destinatario()`
     * deja pasar sin `verificado_otp` para DIRECCION/RETIRO_SUCURSAL/
     * AUTORIZADO: se asume que el agente ya verificó la identidad por
     * teléfono. El autoservicio público (`DestinatarioController`) solo
     * puede FECHA/INSTRUCCION -- este endpoint es el único camino para los
     * otros 3 tipos hasta que exista un proveedor de OTP real.
     */
    public function registrarCambioEntrega(Request $request, Guia $guia, RegistrarCambioEntregaAction $action): JsonResponse
    {
        $data = $request->validate([
            'tipo' => ['required', Rule::in(['FECHA', 'DIRECCION', 'RETIRO_SUCURSAL', 'AUTORIZADO', 'INSTRUCCION'])],
            'nueva_fecha' => ['required_if:tipo,FECHA', 'date'],
            'nueva_direccion_id' => ['required_if:tipo,DIRECCION', 'integer', 'exists:direccion,id'],
            'sucursal_retiro_id' => ['required_if:tipo,RETIRO_SUCURSAL', 'integer', 'exists:branches,id'],
            'autorizado_nombre' => ['required_if:tipo,AUTORIZADO', 'string'],
            'autorizado_doc' => ['required_if:tipo,AUTORIZADO', 'string'],
            'autorizado_relacion' => ['nullable', 'string'],
            'instrucciones' => ['nullable', 'string'],
            'audio_url' => ['nullable', 'string'],
            'recargo' => ['nullable', 'numeric', 'min:0'],
        ]);

        if ($data['tipo'] === 'INSTRUCCION' && empty($data['instrucciones']) && empty($data['audio_url'])) {
            throw ValidationException::withMessages(['instrucciones' => ['Escribí la instrucción o adjuntá un audio.']]);
        }

        $cambio = $action->handle($guia, $data, 'CALLCENTER');

        return response()->json(['data' => $cambio], 201);
    }
}
