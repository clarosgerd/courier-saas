<?php

namespace App\Http\Controllers\Air;

use App\Http\Controllers\Controller;
use App\Models\Vuelo;
use App\Support\Air\CierreVuelo;
use App\Support\Air\VuelosAereos;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * StageAIR · AIR-06 Manifiesto de carga y cierre.
 *
 * Manifiesto imprimible por vuelo (AWB, piezas, peso, naturaleza, origen y destino, ULD, totales y
 * firmas del agente y de la tripulación o rampa). "Cerrar vuelo" bloquea los cambios: exige los ULD
 * cerrados, baja lo que no se confirmó y embarca lo confirmado; se puede reabrir antes del despegue.
 * "Marcar despegue" registra el evento VUE para todas las piezas embarcadas.
 */
#[Group('AIR-06 Manifiesto y cierre', weight: 6)]
class CierreVueloController extends Controller
{
    public function __construct(private CierreVuelo $cierre) {}

    public function show(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.cerrar', $vuelo->origen_id);

        return response()->json(['data' => $this->cierre->manifiesto($vuelo)]);
    }

    /** Manifiesto en PDF (A4 apaisado). */
    public function pdf(Request $request, Vuelo $vuelo): Response
    {
        $this->exigirPermisoEnSucursal($request, 'aire.cerrar', $vuelo->origen_id);
        $local = fn (?string $iso) => $iso ? Carbon::parse($iso)->setTimezone(VuelosAereos::ZONA)->format('d/m/Y H:i') : '—';
        $pdf = Pdf::loadView('pdf.manifiesto-vuelo', ['m' => $this->cierre->manifiesto($vuelo), 'local' => $local, 'empresa' => tenant('name') ?? config('app.name')])
            ->setPaper('a4', 'landscape');

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="manifiesto-'.$vuelo->numero_vuelo.'-'.substr((string) $vuelo->getRawOriginal('fecha'), 0, 10).'.pdf"']);
    }

    /** "Cerrar vuelo". */
    public function cerrar(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.cerrar', $vuelo->origen_id);

        return response()->json(['data' => $this->cierre->cerrar($vuelo, $request->user())]);
    }

    /** Reabrir un vuelo cerrado que no despegó. */
    public function reabrir(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.cerrar', $vuelo->origen_id);

        return response()->json(['data' => $this->cierre->reabrir($vuelo)]);
    }

    /** "Marcar despegue" (por defecto, ahora). */
    public function despegue(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.cerrar', $vuelo->origen_id);
        $d = $request->validate(['salida_real' => ['nullable', 'date']]);

        return response()->json(['data' => $this->cierre->despegue($vuelo, $d['salida_real'] ?? null, $request->user())]);
    }
}
