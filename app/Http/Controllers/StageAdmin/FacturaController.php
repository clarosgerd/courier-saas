<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Jobs\EnviarFacturaErp;
use App\Models\Factura;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\FacturadorNoDisponible;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-13 Facturación ERPbo (admin, cajero). Las facturas se generan solas al cobrar
 * un flete (mostrador / ventanilla) y se envían en cola (`EnviarFacturaErp`); acá se siguen:
 * reintentar las que quedaron con error, corregir datos de una rechazada, ver la respuesta de
 * ERPbo, descargar el PDF y anular.
 *
 * `meta.erp_con_problemas`: hay facturas en cola con error de conexión → la app muestra el banner
 * "Las facturas se encolan y se enviarán automáticamente".
 */
#[Group('ADM-13 Facturación ERPbo', weight: 13)]
class FacturaController extends Controller
{
    public const ESTADOS = ['PENDIENTE', 'ENVIADA', 'EMITIDA', 'RECHAZADA', 'ANULADA'];

    public function index(Request $request, FacturadorElectronico $facturador): JsonResponse
    {
        $filtros = $request->validate([
            'estado' => ['sometimes', Rule::in(self::ESTADOS)],
            'cliente_id' => ['sometimes', 'integer'],
            'desde' => ['sometimes', 'date'],
            'hasta' => ['sometimes', 'date'],
            'q' => ['sometimes', 'string', 'max:60'],
        ]);

        $pagina = Factura::with(['cliente:id,codigo,nombre', 'guias:id,numero'])
            ->when($filtros['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->when($filtros['cliente_id'] ?? null, fn ($q, $id) => $q->where('cliente_id', $id))
            ->when($filtros['desde'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($filtros['hasta'] ?? null, fn ($q, $h) => $q->where('created_at', '<', Carbon::parse($h)->addDay()))
            ->when($filtros['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('nit_ci', 'ilike', "%{$t}%")
                ->orWhere('razon_social', 'ilike', "%{$t}%")->orWhere('erp_numero', 'ilike', "%{$t}%")))
            ->latest('id')->paginate(50);

        return response()->json([
            'data' => collect($pagina->items())->map(fn (Factura $f) => $this->json($f)),
            'meta' => [
                'current_page' => $pagina->currentPage(), 'last_page' => $pagina->lastPage(), 'total' => $pagina->total(),
                'facturador' => $facturador->nombre(),
                'en_cola' => Factura::whereIn('estado', ['PENDIENTE', 'ENVIADA'])->count(),
                'con_error' => Factura::where('estado', 'PENDIENTE')->whereNotNull('ultimo_error')->count(),
                'rechazadas' => Factura::where('estado', 'RECHAZADA')->count(),
                'erp_con_problemas' => Factura::where('estado', 'PENDIENTE')->where('ultimo_error', 'like', 'ERPbo no responde%')->exists(),
            ],
        ]);
    }

    /** Detalle con la respuesta de ERPbo (JSON en panel). */
    public function show(Factura $factura): JsonResponse
    {
        return response()->json(['data' => [...$this->json($factura), 'erp_respuesta' => $factura->erp_respuesta]]);
    }

    /** Corregir NIT/razón social de una factura que todavía no se emitió (rechazada o pendiente). */
    public function update(Request $request, Factura $factura): JsonResponse
    {
        $this->exigirEstado($factura, ['PENDIENTE', 'RECHAZADA'], 'Solo se corrigen facturas que todavía no se emitieron.');
        $factura->update($request->validate([
            'nit_ci' => ['sometimes', 'string', 'max:20'],
            'razon_social' => ['sometimes', 'string', 'max:200'],
        ]));

        return response()->json(['data' => $this->json($factura->fresh())]);
    }

    /** Volver a mandar una pendiente con error o una rechazada (ya corregida). */
    public function reintentar(Factura $factura): JsonResponse
    {
        $this->exigirEstado($factura, ['PENDIENTE', 'RECHAZADA'], 'Solo se reintentan facturas pendientes o rechazadas.');
        $factura->update(['estado' => 'PENDIENTE']);
        EnviarFacturaErp::dispatch($factura->id);

        return response()->json(['data' => $this->json($factura->fresh())], 202);
    }

    /** Anular una emitida: se envía la anulación a ERPbo y, si la acepta, queda ANULADA. */
    public function anular(Request $request, Factura $factura, FacturadorElectronico $facturador): JsonResponse
    {
        $this->exigirEstado($factura, ['EMITIDA'], 'Solo se anula una factura emitida.');
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:200']]);

        try {
            $resultado = $facturador->anular($factura, $datos['motivo']);
        } catch (FacturadorNoDisponible $e) {
            throw ValidationException::withMessages(['factura' => 'ERPbo no responde, probá de nuevo en unos minutos.']);
        }
        if (! $resultado->aceptada) {
            throw ValidationException::withMessages(['factura' => 'ERPbo rechazó la anulación: '.$resultado->motivoRechazo]);
        }

        $factura->update([
            'estado' => 'ANULADA', 'anulada_en' => now(), 'motivo_anulacion' => $datos['motivo'],
            'erp_respuesta' => [...($factura->erp_respuesta ?? []), 'anulacion' => $resultado->respuesta],
        ]);
        activity()->performedOn($factura)->causedBy($request->user())->event('anulada')->log($datos['motivo']);

        return response()->json(['data' => $this->json($factura->fresh())]);
    }

    /** PDF de ERPbo (redirige a su URL). */
    #[Response(302, description: 'Redirige al PDF de la factura en ERPbo (404 si no hay).', type: 'string')]
    public function pdf(Factura $factura): RedirectResponse|JsonResponse
    {
        if (! $factura->erp_url_pdf) {
            return response()->json(['message' => $factura->estado === 'EMITIDA'
                ? 'ERPbo no devolvió PDF para esta factura.'
                : 'La factura todavía no fue emitida.'], 404);
        }

        return redirect()->away($factura->erp_url_pdf);
    }

    private function exigirEstado(Factura $factura, array $estados, string $mensaje): void
    {
        if (! in_array($factura->estado, $estados, true)) {
            throw ValidationException::withMessages(['estado' => $mensaje]);
        }
    }

    private function json(Factura $f): array
    {
        return [
            'id' => $f->id,
            'tipo' => $f->tipo,
            'guias' => $f->guias->pluck('numero'),
            'cliente' => $f->cliente ? ['id' => $f->cliente->id, 'codigo' => $f->cliente->codigo, 'nombre' => $f->cliente->nombre] : null,
            'nit_ci' => $f->nit_ci,
            'razon_social' => $f->razon_social,
            'importe' => (float) $f->importe_total,
            'estado' => $f->estado,
            'numero' => $f->erp_numero,
            'cuf' => $f->erp_cuf,
            'tiene_pdf' => (bool) $f->erp_url_pdf,
            'intentos' => $f->intentos,
            'ultimo_error' => $f->ultimo_error,
            'emitida_en' => $f->emitida_en?->toIso8601String(),
            'anulada_en' => $f->anulada_en?->toIso8601String(),
            'motivo_anulacion' => $f->motivo_anulacion,
            'fecha' => $f->created_at?->toIso8601String(),
        ];
    }
}
