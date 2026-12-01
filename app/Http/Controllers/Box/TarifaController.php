<?php

namespace App\Http\Controllers\Box;

use App\Http\Controllers\Controller;
use App\Models\BoxTarifa;
use App\Support\Box\Casilleros;
use App\Support\Box\CotizadorBox;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageBOX · Tarifas y cambio.
 *
 * Tarifas por modalidad (todas, carga aérea, marítimo, equipaje) en USD por kg cobrable, con la forma
 * de calcular el cobrable (peso real o el mayor entre real y volumétrico), su factor volumétrico, el
 * redondeo, el mínimo en kg y cuál es la predeterminada. Tipo de cambio USD por día (compra y venta):
 * el cobro y la factura son en Bs con la venta vigente (la de hoy o la última anterior); aviso si hoy
 * no se cargó. Cotizador (simulador) para la recepción y el cliente.
 */
#[Group('BOX-07 Tarifas y cambio', weight: 7)]
class TarifaController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => [
            'tarifas' => BoxTarifa::orderByDesc('activa')->orderBy('modalidad')->orderBy('usd_kg')->get()->map(fn ($t) => Casilleros::tarifaJson($t)),
            'tipo_cambio' => CotizadorBox::tipoCambio(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $t = BoxTarifa::create($request->validate($this->reglas(true)) + ['vigente_desde' => CotizadorBox::hoy()]);
        $this->unicaPredeterminada($t);

        return response()->json(['data' => Casilleros::tarifaJson($t->refresh())], 201);
    }

    public function update(Request $request, BoxTarifa $tarifa): JsonResponse
    {
        $tarifa->update($request->validate($this->reglas(false)));
        $this->unicaPredeterminada($tarifa);

        return response()->json(['data' => Casilleros::tarifaJson($tarifa->refresh())]);
    }

    private function unicaPredeterminada(BoxTarifa $t): void
    {
        if ($t->predeterminada) {
            BoxTarifa::where('id', '<>', $t->id)->where('predeterminada', true)->update(['predeterminada' => false]);
        }
    }

    /** Los últimos 30 días (para el gráfico), la venta vigente y si hoy ya se cargó. */
    public function tiposCambio(): JsonResponse
    {
        return response()->json(['data' => [
            'vigente' => CotizadorBox::tipoCambio(),
            /** Falso: mostrar el aviso "Hoy no se cargó el tipo de cambio". */
            'hoy_cargado' => DB::table('tipo_cambio')->where('fecha', CotizadorBox::hoy())->exists(),
            'historial' => DB::table('tipo_cambio')->orderByDesc('fecha')->limit(30)->get(['fecha', 'compra', 'venta'])
                ->map(fn ($t) => ['fecha' => substr((string) $t->fecha, 0, 10), 'compra' => (float) $t->compra, 'venta' => (float) $t->venta]),
        ]]);
    }

    /** Cargar (o corregir) el tipo de cambio de un día (por defecto, hoy). */
    public function guardarTipoCambio(Request $request): JsonResponse
    {
        $d = $request->validate(['fecha' => ['nullable', 'date'], 'compra' => ['required', 'numeric', 'min:0.1', 'max:1000'],
            /** La que se usa para cobrar en Bs. */
            'venta' => ['required', 'numeric', 'min:0.1', 'max:1000', 'gte:compra']]);
        $fecha = $d['fecha'] ?? CotizadorBox::hoy();
        DB::table('tipo_cambio')->updateOrInsert(['fecha' => $fecha], ['compra' => $d['compra'], 'venta' => $d['venta'], 'registrado_por' => $request->user()->id,
            'created_at' => now()->format('Y-m-d H:i:s')]);

        return response()->json(['data' => ['fecha' => $fecha, 'compra' => (float) $d['compra'], 'venta' => (float) $d['venta'], 'vigente' => CotizadorBox::tipoCambio()]], 201);
    }

    /** Peso cobrable e importe en USD y Bs de un paquete. */
    public function cotizar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'peso_kg' => ['required', 'numeric', 'min:0.01', 'max:1000'],
            'largo_cm' => ['nullable', 'numeric', 'min:0'], 'ancho_cm' => ['nullable', 'numeric', 'min:0'], 'alto_cm' => ['nullable', 'numeric', 'min:0'],
            'tarifa_id' => ['required', 'integer', 'exists:box_tarifa,id'],
        ]);

        return response()->json(['data' => CotizadorBox::cobrar((float) $d['peso_kg'], $d['largo_cm'] ?? null, $d['ancho_cm'] ?? null, $d['alto_cm'] ?? null,
            BoxTarifa::findOrFail($d['tarifa_id']))]);
    }

    private function reglas(bool $crear): array
    {
        $req = $crear ? 'required' : 'sometimes';

        return [
            'nombre' => [$req, 'string', 'max:80'],
            'modalidad' => ['sometimes', Rule::in(['TODAS', 'AEREO_CARGA', 'MARITIMO', 'EQUIPAJE'])],
            'usd_kg' => [$req, 'numeric', 'min:0.01', 'max:10000'],
            'cobrable' => ['sometimes', Rule::in(['REAL', 'MAYOR_REAL_VOL'])],
            'redondeo_kg' => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'minimo_kg' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            /** Divisor del volumétrico (largo × ancho × alto en cm / factor = kg). */
            'factor_volumetrico' => ['sometimes', 'numeric', 'min:1000', 'max:10000'],
            /** La que se aplica a los casilleros sin tarifa especial. */
            'predeterminada' => ['sometimes', 'boolean'],
            'activa' => ['sometimes', 'boolean'],
        ];
    }
}
