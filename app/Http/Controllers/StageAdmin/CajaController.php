<?php

namespace App\Http\Controllers\StageAdmin;

use App\Actions\ConfirmarArqueoAction;
use App\Actions\DeclararArqueoAction;
use App\Http\Controllers\Controller;
use App\Models\Arqueo;
use App\Models\Branch;
use App\Models\Jornada;
use App\Models\Pago;
use App\Support\Calendario\Calendario;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-11 Caja y arqueos (admin, cajero).
 *
 * - `GET /caja/dia`: por sucursal y fecha -- jornadas de mensajeros (efectivo esperado, entregado,
 *   diferencia), cierres del mostrador, pagos QR para conciliar y totales.
 * - "Arquear" una jornada abierta: el cajero cuenta el efectivo con el mensajero delante; se
 *   declara y se confirma en el acto (`DeclararArqueoAction` + `ConfirmarArqueoAction`).
 * - Bandeja de declarados (cierres desde la app del mensajero o del mostrador): "Confirmar" o
 *   "Registrar diferencia" con lo que el cajero contó.
 * - Conciliar o rechazar pagos QR (sin pasarela integrada, se cargan a mano en el mostrador).
 *
 * Denominaciones (opcionales): {"200": 2, "100": 1, "0.5": 3} = billetes/monedas en Bs; si vienen,
 * tienen que sumar el monto.
 */
#[Group('ADM-11 Caja y arqueos', weight: 11)]
class CajaController extends Controller
{
    private const DENOMINACIONES = ['200', '100', '50', '20', '10', '5', '2', '1', '0.5', '0.2', '0.1'];

    public function __construct(
        private DeclararArqueoAction $declarar,
        private ConfirmarArqueoAction $confirmar,
    ) {}

    public function dia(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'sucursal_id' => ['required', 'integer', Rule::exists('branches', 'id')],
            'fecha' => ['sometimes', 'date'],
        ]);
        $sucursal = Branch::findOrFail($datos['sucursal_id']);
        $fecha = Carbon::parse($datos['fecha'] ?? Calendario::hoy())->startOfDay();
        [$desde, $hasta] = [Calendario::inicioDelDia($fecha), Calendario::inicioDelDia($fecha->copy()->addDay())];

        $jornadas = Jornada::with(['user:id,name', 'vehiculo:id,placa', 'arqueos' => fn ($q) => $q->latest('id')])
            ->where('sucursal_id', $sucursal->id)->whereDate('fecha', $fecha->toDateString())->orderBy('id')->get();
        $esperadoPorJornada = Pago::whereIn('jornada_id', $jornadas->pluck('id'))
            ->where('medio', 'EFECTIVO')->where('estado', 'CONFIRMADO')
            ->groupBy('jornada_id')->selectRaw('jornada_id, sum(importe) as total')->pluck('total', 'jornada_id');

        $cierresMostrador = Arqueo::with('responsable:id,name')->whereNull('jornada_id')->where('sucursal_id', $sucursal->id)
            ->where('realizado_en', '>=', $desde)->where('realizado_en', '<', $hasta)->orderBy('realizado_en')->get();

        $qr = Pago::with(['guia:id,numero', 'cobradoPor:id,name', 'conciliadoPor:id,name'])
            ->where('sucursal_id', $sucursal->id)->where('medio', 'QR')
            ->where('pagado_en', '>=', $desde)->where('pagado_en', '<', $hasta)->orderBy('pagado_en')->get();

        $filasJornada = $jornadas->map(function (Jornada $j) use ($esperadoPorJornada) {
            $arqueo = $j->arqueos->first();

            return [
                'jornada_id' => $j->id,
                'mensajero' => $j->user?->name,
                'vehiculo' => $j->vehiculo?->placa,
                'estado_jornada' => $j->estado,
                // Con arqueo: lo que quedó en el arqueo; sin arqueo todavía: lo cobrado en efectivo hasta ahora.
                'esperado' => $arqueo ? (float) $arqueo->importe_esperado : round((float) ($esperadoPorJornada[$j->id] ?? 0), 2),
                'entregado' => $arqueo ? (float) $arqueo->importe_entregado : null,
                'diferencia' => $arqueo ? (float) $arqueo->diferencia : null,
                'arqueo' => $arqueo ? $this->arqueoJson($arqueo) : null,
            ];
        })->values();

        $todosArqueos = $jornadas->flatMap->arqueos->merge($cierresMostrador);

        return response()->json(['data' => [
            'sucursal' => ['id' => $sucursal->id, 'nombre' => $sucursal->name],
            'fecha' => $fecha->toDateString(),
            'jornadas' => $filasJornada,
            'cierres_mostrador' => $cierresMostrador->map(fn (Arqueo $a) => [...$this->arqueoJson($a), 'responsable' => $a->responsable?->name])->values(),
            'pagos_qr' => $qr->map(fn (Pago $p) => [
                'id' => $p->id, 'referencia' => $p->referencia_externa, 'guia' => $p->guia?->numero, 'concepto' => $p->concepto,
                'importe' => (float) $p->importe, 'hora' => $p->pagado_en?->toIso8601String(), 'cobrado_por' => $p->cobradoPor?->name,
                'estado' => $p->estado, 'conciliado' => $p->conciliado_en !== null, 'conciliado_por' => $p->conciliadoPor?->name,
            ])->values(),
            'pendientes_de_confirmar' => $todosArqueos->where('estado', 'DECLARADO')->count(),
            'totales' => [
                'efectivo_esperado' => round($filasJornada->sum('esperado') + $cierresMostrador->sum(fn ($a) => (float) $a->importe_esperado), 2),
                'efectivo_entregado' => round($todosArqueos->sum(fn ($a) => (float) $a->importe_entregado), 2),
                'diferencia' => round($todosArqueos->sum(fn ($a) => (float) $a->diferencia), 2),
                'qr' => round((float) $qr->where('estado', 'CONFIRMADO')->sum('importe'), 2),
                'qr_sin_conciliar' => $qr->where('estado', 'CONFIRMADO')->whereNull('conciliado_en')->count(),
            ],
        ]]);
    }

    /** Bandeja: arqueos declarados (mensajeros y mostrador) esperando que el cajero los cuente. */
    public function bandeja(Request $request): JsonResponse
    {
        $datos = $request->validate(['sucursal_id' => ['sometimes', 'integer']]);

        $arqueos = Arqueo::with(['responsable:id,name', 'jornada:id,fecha', 'sucursal:id,abreviatura,name'])
            ->where('estado', 'DECLARADO')
            ->when($datos['sucursal_id'] ?? null, fn ($q, $id) => $q->where('sucursal_id', $id))
            // Roles por sucursal: solo las sucursales donde puede manejar la caja.
            ->when($this->sucursalesPermitidas($request, 'caja.gestionar'), fn ($q, $ids) => $q->whereIn('sucursal_id', $ids))
            ->orderBy('declarado_en')->get();

        return response()->json(['data' => $arqueos->map(fn (Arqueo $a) => [
            ...$this->arqueoJson($a),
            'responsable' => $a->responsable?->name,
            'origen' => $a->jornada_id ? 'MENSAJERO' : 'MOSTRADOR',
            'sucursal' => $a->sucursal?->abreviatura ?? $a->sucursal?->name,
        ])->values()]);
    }

    /** "Arquear" en caja una jornada que el mensajero todavía no cerró desde la app. */
    #[BodyParameter('importe_entregado', type: 'float', description: 'Efectivo que entrega el mensajero.', required: true)]
    #[BodyParameter('denominaciones', type: 'array<string, int>', description: 'Billetes/monedas en Bs: {"200": 1, "50": 2}. Si viene, tiene que sumar el monto.')]
    #[BodyParameter('observaciones', type: 'string|null')]
    public function arquearJornada(Request $request, Jornada $jornada): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'caja.gestionar', $jornada->sucursal_id);
        $datos = $this->validarConteo($request, 'importe_entregado');

        $arqueo = DB::transaction(function () use ($jornada, $datos) {
            $arqueo = $this->declarar->handle($jornada, $datos);

            return $this->confirmar->handle($arqueo);
        });

        return response()->json(['data' => $this->arqueoJson($arqueo->fresh())], 201);
    }

    /**
     * Confirmar un arqueo declarado. Sin `importe_contado` = el cajero coincide con lo declarado.
     * Con `importe_contado` distinto = "Registrar diferencia": queda lo contado y lo declarado en
     * las observaciones.
     */
    #[BodyParameter('importe_contado', type: 'float', description: 'Lo que contó el cajero; si difiere de lo declarado, "registrar diferencia".')]
    #[BodyParameter('denominaciones', type: 'array<string, int>', description: 'Billetes/monedas en Bs: {"200": 1, "50": 2}. Si viene, tiene que sumar el monto.')]
    #[BodyParameter('observaciones', type: 'string|null')]
    public function confirmarArqueo(Request $request, Arqueo $arqueo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'caja.gestionar', $arqueo->sucursal_id);
        $datos = $this->validarConteo($request, 'importe_contado', requerido: false);

        $arqueo = DB::transaction(function () use ($arqueo, $datos) {
            if (isset($datos['importe_contado']) && (float) $datos['importe_contado'] !== (float) $arqueo->importe_entregado) {
                $nota = 'Declarado Bs '.number_format((float) $arqueo->importe_entregado, 2, ',', '.')
                    .', contado en caja Bs '.number_format((float) $datos['importe_contado'], 2, ',', '.').'.';
                $arqueo->update([
                    'importe_entregado' => $datos['importe_contado'],
                    'denominaciones' => $datos['denominaciones'] ?? $arqueo->denominaciones,
                    'observaciones' => trim(($arqueo->observaciones ? $arqueo->observaciones.' ' : '').$nota.' '.($datos['observaciones'] ?? '')),
                ]);
                $arqueo->refresh(); // `diferencia` es una columna generada
            } elseif (! empty($datos['observaciones'])) {
                $arqueo->update(['observaciones' => trim(($arqueo->observaciones ?? '').' '.$datos['observaciones'])]);
            }

            return $this->confirmar->handle($arqueo);
        });

        return response()->json(['data' => $this->arqueoJson($arqueo->fresh())]);
    }

    /** Conciliar un pago QR con el banco, o rechazarlo (no se acreditó). */
    public function conciliarPago(Request $request, Pago $pago): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'caja.gestionar', $pago->sucursal_id);
        $datos = $request->validate([
            'resultado' => ['required', Rule::in(['CONCILIADO', 'RECHAZADO'])],
            'observaciones' => ['required_if:resultado,RECHAZADO', 'nullable', 'string', 'max:500'],
        ], ['observaciones.required_if' => 'Indicá por qué se rechaza el pago.']);

        if ($pago->medio !== 'QR') {
            throw ValidationException::withMessages(['pago' => 'Solo se concilian pagos QR.']);
        }
        if ($pago->conciliado_en || $pago->estado !== 'CONFIRMADO') {
            throw ValidationException::withMessages(['pago' => 'Este pago ya fue conciliado o rechazado.']);
        }

        $pago->update($datos['resultado'] === 'CONCILIADO'
            ? ['conciliado_en' => now(), 'conciliado_por' => $request->user()->id]
            : ['estado' => 'RECHAZADO', 'conciliado_en' => now(), 'conciliado_por' => $request->user()->id]);
        activity()->performedOn($pago)->causedBy($request->user())->event(strtolower($datos['resultado']))
            ->log($datos['observaciones'] ?? 'Pago QR '.$pago->referencia_externa.' conciliado');

        return response()->json(['data' => [
            'id' => $pago->id, 'estado' => $pago->estado, 'conciliado' => true,
            'conciliado_por' => $request->user()->name, 'conciliado_en' => $pago->conciliado_en->toIso8601String(),
        ]]);
    }

    // ---- Apoyo -----------------------------------------------------------------------------

    private function validarConteo(Request $request, string $campoMonto, bool $requerido = true): array
    {
        $datos = $request->validate([
            $campoMonto => [$requerido ? 'required' : 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'denominaciones' => ['nullable', 'array:'.implode(',', self::DENOMINACIONES)],
            'denominaciones.*' => ['integer', 'min:0', 'max:100000'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ], ['denominaciones.array' => 'Denominaciones válidas (Bs): '.implode(', ', self::DENOMINACIONES).'.']);

        if (! empty($datos['denominaciones']) && isset($datos[$campoMonto])) {
            $suma = round(collect($datos['denominaciones'])->reduce(fn ($t, $cantidad, $valor) => $t + (float) $valor * $cantidad, 0.0), 2);
            if ($suma !== round((float) $datos[$campoMonto], 2)) {
                throw ValidationException::withMessages(['denominaciones' => 'El conteo por denominación suma Bs '.number_format($suma, 2, ',', '.')
                    .', no Bs '.number_format((float) $datos[$campoMonto], 2, ',', '.').'.']);
            }
        }

        return $datos;
    }

    private function arqueoJson(Arqueo $a): array
    {
        return [
            'id' => $a->id,
            'jornada_id' => $a->jornada_id,
            'esperado' => (float) $a->importe_esperado,
            'entregado' => (float) $a->importe_entregado,
            'diferencia' => (float) $a->diferencia,
            'denominaciones' => $a->denominaciones,
            'estado' => $a->estado,
            'observaciones' => $a->observaciones,
            'declarado_en' => $a->declarado_en?->toIso8601String(),
            'confirmado_en' => $a->confirmado_en?->toIso8601String(),
        ];
    }
}
