<?php

namespace App\Http\Controllers\Air;

use App\Actions\Mostrador\EntregarEnVentanillaAction;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Guia;
use App\Support\Air\AceptacionAerea;
use App\Support\Air\AlmacenajeAereo;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageAIR · AIR-07 Entrega en aeropuerto (pestaña Entregas).
 *
 * Buscador por AWB ("930-12345675" o el número) o por el CI del consignatario. Detalle con días en
 * almacén y el almacenaje calculado (`aereo.almacenaje_*`: días gratis y Bs por kg tarifable por
 * día), más el flete si era por cobrar. Entregar: se leen todas las piezas, se cobra (efectivo o QR,
 * con factura del flete y el almacenaje) y se guardan el CI, la foto y la firma de quien retira. Es
 * la entrega en ventanilla de ADM-21 con lo propio del aeropuerto.
 */
#[Group('AIR-07 Llegada y entrega en aeropuerto', weight: 7)]
class EntregaController extends Controller
{
    public function __construct(private EntregarEnVentanillaAction $ventanilla) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true, description: 'Aeropuerto de destino.')]
    #[QueryParameter('q', type: 'string', description: 'AWB (930-12345675 o el número) o CI del consignatario. Sin `q`: las listas para entregar.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer'], 'q' => ['nullable', 'string', 'max:30']]);
        $this->exigirPermisoEnSucursal($request, 'aire.entregar', (int) $f['sucursal_id']);
        $q = trim((string) ($f['q'] ?? ''));
        $numero = preg_match('/^(\d{3})-?(\d{7})\d$/', $q, $m) ? (int) $m[2] : (ctype_digit($q) && strlen($q) <= 9 ? (int) $q : null);
        $guias = Guia::with('cliente:id,nombre')->where('tipo', 'AWB')->where('sucursal_destino_id', $f['sucursal_id'])
            ->whereNotExists(fn ($x) => $x->from('interlinea_envio')->whereColumn('interlinea_envio.guia_id', 'guia.id'))
            ->when($q === '', fn ($w) => $w->whereIn('estado', EntregarEnVentanillaAction::ESTADOS_DISPONIBLE))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereRaw("destinatario->>'documento' = ?", [$q])->when($numero, fn ($y) => $y->orWhere('numero', $numero))))
            ->orderBy('created_at')->limit(100)->get();

        return response()->json(['data' => $guias->map(fn (Guia $g) => $this->json($g))->values()]);
    }

    public function show(Request $request, string $guia): JsonResponse
    {
        $g = $this->awb($request, $guia);

        return response()->json(['data' => $this->json($g) + ['piezas' => $g->piezas()->orderBy('nro_pieza')->pluck('codigo')]]);
    }

    /** Entregar (multipart): piezas leídas, cobro, CI, foto y firma de quien retira. */
    public function store(Request $request, string $guia): JsonResponse
    {
        $g = $this->awb($request, $guia);
        $d = $request->validate([
            'receptor_nombre' => ['required', 'string', 'max:150'], 'receptor_doc' => ['required', 'string', 'max:20'],
            'receptor_parentesco' => ['nullable', 'string', 'max:50'],
            /** Códigos leídos: tienen que ser todas las piezas de la AWB. */
            'piezas' => ['required', 'array', 'min:1'], 'piezas.*' => ['string', 'max:60'],
            /** Foto del CI de quien retira. */
            'documento_foto' => ['required', 'image', 'max:6144'],
            'foto' => ['required', 'image', 'max:6144'], 'firma' => ['required', 'image', 'max:2048'],
            'cobro' => ['nullable', 'array'], 'cobro.medio' => ['nullable', Rule::in(['EFECTIVO', 'QR'])],
            'cobro.recibido' => ['nullable', 'numeric', 'min:0'], 'cobro.referencia' => ['nullable', 'string', 'max:100'],
            'factura' => ['nullable', 'array'], 'factura.nit_ci' => ['nullable', 'string', 'max:20'], 'factura.razon_social' => ['nullable', 'string', 'max:200'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ]);
        $almacenaje = AlmacenajeAereo::calculo($g);
        $dir = "entregas/{$g->id}";
        $d['documento_url'] = $request->file('documento_foto')->store($dir, 'local');
        $d['foto_url'] = $request->file('foto')->store($dir, 'local');
        $d['firma_url'] = $request->file('firma')->store($dir, 'local');
        $r = $this->ventanilla->entregar($g->load('piezas'), $d, Branch::findOrFail($g->sucursal_destino_id), $request->user());

        return response()->json(['data' => [
            'awb' => AceptacionAerea::awb($r['guia']), 'estado' => $r['guia']->estado, 'almacenaje' => $almacenaje,
            'pagos' => collect($r['pagos'])->map(fn ($p) => ['concepto' => $p->concepto, 'medio' => $p->medio, 'importe' => (float) $p->importe])->values(),
            'cambio' => $r['cambio'],
        ]], 201);
    }

    private function awb(Request $request, string $id): Guia
    {
        $g = Guia::where('tipo', 'AWB')->findOrFail($id);
        $this->exigirPermisoEnSucursal($request, 'aire.entregar', $g->sucursal_destino_id);
        if (DB::table('interlinea_envio')->where('guia_id', $g->id)->exists()) {
            throw ValidationException::withMessages(['guia' => 'Es una AWB de interlínea: se entrega al courier en la pestaña Interlínea.']);
        }

        return $g;
    }

    private function json(Guia $g): array
    {
        $pendiente = in_array($g->estado, ['ENT', 'ANU'], true) ? [] : $this->ventanilla->pendienteDeCobro($g);

        return [
            'id' => $g->id, 'awb' => AceptacionAerea::awb($g), 'estado' => $g->estado,
            /** ALD (recibida completa en el aeropuerto) o CUS: se puede entregar. */
            'disponible' => in_array($g->estado, EntregarEnVentanillaAction::ESTADOS_DISPONIBLE, true),
            'expedidor' => $g->cliente?->nombre, 'consignatario' => $g->destinatario['nombre'] ?? null, 'consignatario_documento' => $g->destinatario['documento'] ?? null,
            'piezas_total' => (int) $g->total_piezas, 'peso_tarifable_kg' => (float) $g->peso_tarifable_kg, 'modalidad_pago' => $g->modalidad_pago,
            'almacenaje' => AlmacenajeAereo::calculo($g),
            /** Lo que se cobra al entregar: FLETE (por cobrar) y ALMACENAJE. */
            'por_cobrar' => $pendiente, 'total_por_cobrar' => round(array_sum($pendiente), 2),
        ];
    }
}
