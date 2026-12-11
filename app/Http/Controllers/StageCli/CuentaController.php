<?php

namespace App\Http\Controllers\StageCli;

use App\Actions\CuentasCorrientes\CuentaCorrienteAction;
use App\Models\CobroQr;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\Pago;
use App\Support\Cli\EnviosCliente;
use App\Support\Clientes\CreditoCliente;
use App\Support\Facturacion\VerificadorNit;
use App\Support\Pagos\CobrosQr;
use App\Support\Pagos\SaldoFavor;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * StageCLI · CLI-15 Pagos, facturas y estado de cuenta. El estado de cuenta es solo de clientes a
 * crédito: saldo, vencido, línea y disponible, movimientos (cargos y abonos) con saldo acumulado y
 * los cortes mensuales; "Pagar saldo con QR" abona la cuenta corriente cuando se confirma el pago.
 */
#[Group('CLI-15 Pagos y facturas', weight: 15)]
class CuentaController extends CliController
{
    public function __construct(private CuentaCorrienteAction $cuentas, private CobrosQr $cobros) {}

    #[QueryParameter('desde', type: 'string', description: 'YYYY-MM-DD.')]
    #[QueryParameter('hasta', type: 'string', description: 'YYYY-MM-DD.')]
    public function pagos(Request $request): JsonResponse
    {
        [$desde, $hasta] = $this->rango($request);
        $pagina = Pago::with('guia:id,numero')->where('cliente_id', $this->cliente($request)->id)
            ->when($desde, fn ($q) => $q->where('pagado_en', '>=', $desde))->when($hasta, fn ($q) => $q->where('pagado_en', '<', $hasta))
            ->orderByDesc('pagado_en')->orderByDesc('id')->paginate(20);

        return response()->json([
            'data' => collect($pagina->items())->map(fn (Pago $p) => [
                'id' => $p->id,
                'fecha' => EnviosCliente::local($p->getRawOriginal('pagado_en')),
                'guia' => $p->guia ? ['id' => $p->guia->id, 'numero' => $p->guia->numero] : null,
                /** FLETE (de una guía), COD (contra entrega) o ABONO_CC (pago de la cuenta corriente). */
                'concepto' => $p->concepto,
                'medio' => $p->medio, 'importe' => (float) $p->importe, 'estado' => $p->estado,
                'referencia' => $p->referencia_externa,
            ])->values(),
            'meta' => ['current_page' => $pagina->currentPage(), 'last_page' => $pagina->lastPage(), 'total' => $pagina->total()],
        ]);
    }

    #[QueryParameter('desde', type: 'string', description: 'YYYY-MM-DD.')]
    #[QueryParameter('hasta', type: 'string', description: 'YYYY-MM-DD.')]
    public function facturas(Request $request): JsonResponse
    {
        [$desde, $hasta] = $this->rango($request);
        $pagina = Factura::withCount('guias')->where('cliente_id', $this->cliente($request)->id)->where('estado', '<>', 'ANULADA')
            ->when($desde, fn ($q) => $q->where('created_at', '>=', $desde))->when($hasta, fn ($q) => $q->where('created_at', '<', $hasta))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(20);

        return response()->json([
            'data' => collect($pagina->items())->map(fn (Factura $f) => [
                'id' => $f->id,
                /** Número de ERPbo (null hasta que se emite). */
                'numero' => $f->erp_numero,
                'fecha' => substr((string) EnviosCliente::local($f->getRawOriginal('emitida_en') ?? $f->getRawOriginal('created_at')), 0, 10) ?: null,
                'tipo' => $f->tipo, 'periodo' => $f->periodo ? substr((string) $f->getRawOriginal('periodo'), 0, 7) : null,
                'importe' => (float) $f->importe_total, 'guias' => (int) $f->guias_count,
                /** PENDIENTE / ENVIADA (en proceso), EMITIDA, RECHAZADA. */
                'estado' => $f->estado,
                'tiene_pdf' => $f->urlDocumento() !== null,
            ])->values(),
            'meta' => ['current_page' => $pagina->currentPage(), 'last_page' => $pagina->lastPage(), 'total' => $pagina->total()],
        ]);
    }

    /**
     * Descargar el PDF de la factura: redirige a él (enlace firmado, vence a los 7 días). Pedido como
     * JSON devuelve `{data: {url}}`, para que la app lo abra en otra pestaña (una redirección no se
     * puede seguir con el token).
     */
    public function facturaPdf(Request $request, int $factura): RedirectResponse|JsonResponse
    {
        $f = Factura::where('cliente_id', $this->cliente($request)->id)->findOrFail($factura);
        if (! $url = $f->urlDocumento()) {
            return response()->json(['message' => 'La factura todavía no fue emitida.'], 404);
        }

        return $request->expectsJson() ? response()->json(['data' => ['url' => $url]]) : redirect()->away($url);
    }

    /**
     * Verificar el NIT de los datos de factura en el padrón del SIN antes de pagar: VALIDO, INVALIDO o
     * NO_DISPONIBLE, con el mensaje para mostrar.
     */
    public function verificarNit(Request $request, VerificadorNit $verificador): JsonResponse
    {
        $d = $request->validate(['nit' => ['required', 'string', 'max:20']]);

        return response()->json(['data' => $verificador->verificar($d['nit'])]);
    }

    /** Saldo a favor (lo que la empresa le debe, p. ej. por una guía dividida que pagó de más): se usa al pagar un envío. */
    public function saldoFavor(Request $request): JsonResponse
    {
        return response()->json(['data' => SaldoFavor::resumen($this->cliente($request)->id)]);
    }

    /** Estado de cuenta (solo clientes a crédito). */
    #[QueryParameter('desde', type: 'string', description: 'YYYY-MM-DD (movimientos desde; el saldo inicial se calcula).')]
    #[QueryParameter('hasta', type: 'string', description: 'YYYY-MM-DD.')]
    public function estado(Request $request): JsonResponse
    {
        $cliente = $this->cliente($request);
        $this->exigirCredito($cliente);
        [$desde, $hasta] = $this->rango($request);
        $estado = $this->cuentas->estado($cliente);

        $saldoInicial = $desde ? round((float) CuentaCorrienteMov::where('cliente_id', $cliente->id)->where('fecha', '<', $desde)->sum('importe'), 2) : 0.0;
        $acumulado = $saldoInicial;
        $movs = CuentaCorrienteMov::with(['guia:id,numero', 'factura:id,erp_numero'])->where('cliente_id', $cliente->id)
            ->when($desde, fn ($q) => $q->where('fecha', '>=', $desde))->when($hasta, fn ($q) => $q->where('fecha', '<', $hasta))
            ->orderBy('fecha')->orderBy('id')->get()
            ->map(function (CuentaCorrienteMov $m) use (&$acumulado) {
                $acumulado = round($acumulado + (float) $m->importe, 2);

                return [
                    'fecha' => substr((string) $m->getRawOriginal('fecha'), 0, 10), 'tipo' => $m->tipo, 'descripcion' => $m->descripcion,
                    'guia' => $m->guia?->numero, 'factura' => $m->factura?->erp_numero,
                    'cargo' => $m->importe > 0 ? (float) $m->importe : null, 'abono' => $m->importe < 0 ? (float) -$m->importe : null,
                    'vence_en' => $m->vence_en?->toDateString(), 'saldo' => $acumulado,
                ];
            });

        return response()->json(['data' => [
            'saldo' => $estado['saldo'],
            /** En rojo: "Tu cuenta tiene saldo vencido de Bs …". */
            'vencido' => $estado['vencido'],
            'dias_mora' => $estado['dias_mora'],
            'linea' => (float) $cliente->limite_credito,
            'disponible' => CreditoCliente::disponible($cliente),
            'dias_credito' => (int) $cliente->dias_credito,
            'ultimo_pago' => $estado['ultimo_pago'],
            'saldo_inicial' => $saldoInicial,
            'movimientos' => $movs->values(),
            /** Cortes mensuales: la factura agrupada de cada mes. */
            'cortes' => Factura::withCount('guias')->where('cliente_id', $cliente->id)->where('tipo', 'AGRUPADA')->orderByDesc('periodo')->limit(24)->get()
                ->map(fn (Factura $f) => [
                    'factura_id' => $f->id, 'periodo' => substr((string) $f->getRawOriginal('periodo'), 0, 7), 'guias' => (int) $f->guias_count,
                    'importe' => (float) $f->importe_total, 'estado' => $f->estado, 'numero' => $f->erp_numero,
                ])->values(),
            'qr_pendiente' => ($qr = CobroQr::where('cliente_id', $cliente->id)->where('concepto', 'SALDO')->where('estado', 'ESPERANDO')->latest('id')->first())
                ? CobrosQr::json($this->cobros->actualizar($qr)) : null,
        ]]);
    }

    /** "Pagar saldo con QR": por defecto todo el saldo; se puede pagar una parte. */
    #[BodyParameter('importe', type: 'float|null', description: 'Default: el saldo. No puede superarlo.')]
    public function pagarSaldo(Request $request): JsonResponse
    {
        $cliente = $this->cliente($request);
        $this->exigirCredito($cliente);
        $d = $request->validate(['importe' => ['nullable', 'numeric', 'min:1']]);
        $saldo = CreditoCliente::saldo($cliente);
        if ($saldo <= 0) {
            throw ValidationException::withMessages(['importe' => 'No tienes saldo por pagar.']);
        }
        $importe = round((float) ($d['importe'] ?? $saldo), 2);
        if ($importe > round($saldo, 2)) {
            throw ValidationException::withMessages(['importe' => 'El importe supera tu saldo (Bs '.number_format($saldo, 2, ',', '.').').']);
        }

        return response()->json(['data' => CobrosQr::json($this->cobros->emitir($cliente, null, 'SALDO', $importe, $this->clienteUsuario($request)))], 201);
    }

    /** El QR de pago de saldo en curso (estado al día). */
    public function qrSaldo(Request $request): JsonResponse
    {
        $cobro = CobroQr::where('cliente_id', $this->cliente($request)->id)->where('concepto', 'SALDO')->where('estado', '<>', 'ANULADO')->latest('id')->first();
        abort_unless($cobro, 404, 'No hay un pago de saldo con QR.');

        return response()->json(['data' => CobrosQr::json($this->cobros->actualizar($cobro))]);
    }

    private function exigirCredito($cliente): void
    {
        if ($cliente->modalidad_pago !== 'CREDITO') {
            abort(response()->json(['message' => 'Tu cuenta no tiene crédito: el estado de cuenta es para clientes a crédito.', 'codigo' => 'SIN_CREDITO'], 403));
        }
    }

    /** @return array{0: string|null, 1: string|null} */
    private function rango(Request $request): array
    {
        $d = $request->validate(['desde' => ['sometimes', 'date_format:Y-m-d'], 'hasta' => ['sometimes', 'date_format:Y-m-d']]);

        return [
            isset($d['desde']) ? "{$d['desde']} 00:00:00" : null,
            isset($d['hasta']) ? Carbon::parse($d['hasta'])->addDay()->format('Y-m-d').' 00:00:00' : null,
        ];
    }
}
