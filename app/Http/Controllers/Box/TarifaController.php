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
 * Tarifas por modalidad (aéreo, marítimo, equipaje) en USD por kg cobrable, con la forma de calcular
 * el cobrable (peso real o el mayor entre real y volumétrico), el redondeo y el mínimo. Tipo de
 * cambio USD → Bs por día: el cobro y la factura son en Bs con el vigente (el de hoy o el último
 * anterior). Cotizador para la recepción y el cliente.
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
        return response()->json(['data' => Casilleros::tarifaJson(BoxTarifa::create($request->validate($this->reglas(true))))], 201);
    }

    public function update(Request $request, BoxTarifa $tarifa): JsonResponse
    {
        $tarifa->update($request->validate($this->reglas(false)));

        return response()->json(['data' => Casilleros::tarifaJson($tarifa->refresh())]);
    }

    /** Historial de los últimos 30 tipos de cambio y el vigente. */
    public function tiposCambio(): JsonResponse
    {
        return response()->json(['data' => [
            'vigente' => CotizadorBox::tipoCambio(),
            'historial' => DB::table('tipo_cambio')->orderByDesc('fecha')->limit(30)->get(['fecha', 'usd_bs'])
                ->map(fn ($t) => ['fecha' => substr((string) $t->fecha, 0, 10), 'usd_bs' => (float) $t->usd_bs]),
        ]]);
    }

    /** Cargar (o corregir) el tipo de cambio de un día (por defecto, hoy). */
    public function guardarTipoCambio(Request $request): JsonResponse
    {
        $d = $request->validate(['fecha' => ['nullable', 'date'], 'usd_bs' => ['required', 'numeric', 'min:0.1', 'max:1000']]);
        $fecha = $d['fecha'] ?? now()->setTimezone('America/La_Paz')->toDateString();
        DB::table('tipo_cambio')->updateOrInsert(['fecha' => $fecha], ['usd_bs' => $d['usd_bs'], 'registrado_por' => $request->user()->id, 'created_at' => now()->format('Y-m-d H:i:s')]);

        return response()->json(['data' => ['fecha' => $fecha, 'usd_bs' => (float) $d['usd_bs'], 'vigente' => CotizadorBox::tipoCambio()]], 201);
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
            'modalidad' => [$req, Rule::in(['AEREO', 'MARITIMO', 'EQUIPAJE'])],
            'usd_kg' => [$req, 'numeric', 'min:0.01', 'max:10000'],
            'cobrable' => ['sometimes', Rule::in(['REAL', 'MAYOR_REAL_VOL'])],
            'redondeo_kg' => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'minimo_usd' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'activa' => ['sometimes', 'boolean'],
        ];
    }
}
