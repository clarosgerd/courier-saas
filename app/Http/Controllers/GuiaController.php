<?php

namespace App\Http\Controllers;

use App\Actions\CreateGuiaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\Guia;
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
            'payment_type' => ['nullable', 'in:cod,prepaid'],
            'cod_amount' => ['nullable', 'numeric', 'min:0'],
            'courier_id' => ['nullable', 'integer', 'exists:users,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);

        // Ventanilla (quien pega esta ruta es admin/operador, ver routes/tenant.php):
        // el cliente trae el paquete, ya está en la sucursal.
        $guia = $action->handle([...$data, 'canal' => 'MOSTRADOR']);

        return response()->json(['data' => $guia], 201);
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
            'Content-Disposition' => "inline; filename=\"{$guia->piezas->first()?->codigo}.pdf\"",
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
}
