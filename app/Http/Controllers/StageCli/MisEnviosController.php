<?php

namespace App\Http\Controllers\StageCli;

use App\Actions\CuentasCorrientes\CuentaCorrienteAction;
use App\Models\CobroQr;
use App\Models\CuentaCorrienteMov;
use App\Models\Guia;
use App\Models\Pago;
use App\Support\Calendario\Calendario;
use App\Support\Cli\EnviosCliente;
use App\Support\Clientes\CreditoCliente;
use App\Support\Pagos\CobrosQr;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * StageCLI · CLI-03 Inicio, CLI-11 Mis envíos y CLI-12 Detalle del envío. En un cliente corporativo
 * se ven los envíos de todo el NIT.
 */
#[Group('CLI-03/11/12 Mis envíos', weight: 11)]
class MisEnviosController extends CliController
{
    public function __construct(private EnviosCliente $envios) {}

    /** CLI-03: indicadores, "En camino hoy", envíos activos (5) y el aviso de saldo vencido. */
    public function inicio(Request $request): JsonResponse
    {
        $cliente = $this->cliente($request);
        $base = fn () => $this->envios->base($cliente);
        // Mismo cálculo que el estado de cuenta (y StageADMIN): cargos vencidos menos lo abonado.
        $estado = $cliente->modalidad_pago === 'CREDITO' ? app(CuentaCorrienteAction::class)->estado($cliente) : null;
        $vencido = (float) ($estado['vencido'] ?? 0);
        $saldo = CreditoCliente::saldo($cliente);

        return response()->json(['data' => [
            'saludo' => 'Hola, '.Str::before(trim($this->clienteUsuario($request)->nombre), ' '),
            'kpis' => [
                'activos' => $this->envios->filtrar($base(), 'activos')->count(),
                'entregados_mes' => $base()->where('estado', 'ENT')->where('entregada_en', '>=', Calendario::inicioDelMes()->format('Y-m-d H:i:s'))->count(),
                'con_incidencia' => $this->envios->filtrar($base(), 'incidencia')->count(),
                'saldo_por_pagar' => round(max(0, $saldo), 2),
            ],
            'en_camino_hoy' => $this->envios->lista($this->envios->conResumen($base()->where('estado', 'RUT'))->latest('updated_at')->limit(10)->get()),
            'activos' => $this->envios->lista($this->envios->conResumen($this->envios->filtrar($base(), 'activos'))->latest('created_at')->limit(5)->get()),
            /** Solo clientes a crédito. `bloqueado`: tiene saldo vencido ("Paga para seguir enviando a crédito"). */
            'credito' => $cliente->modalidad_pago === 'CREDITO' ? [
                'linea' => (float) $cliente->limite_credito, 'saldo' => round($saldo, 2),
                'disponible' => CreditoCliente::disponible($cliente), 'vencido' => round($vencido, 2), 'bloqueado' => $vencido > 0,
            ] : null,
        ]]);
    }

    #[QueryParameter('filtro', type: "'todos'|'activos'|'entregados'|'incidencia'|'por_cobrar'", description: 'Chips de la lista (default todos).')]
    #[QueryParameter('q', type: 'string', description: 'Número de guía, destinatario o su celular.')]
    #[QueryParameter('desde', type: 'string', description: 'YYYY-MM-DD (fecha de creación).')]
    #[QueryParameter('hasta', type: 'string', description: 'YYYY-MM-DD.')]
    public function index(Request $request): JsonResponse
    {
        $pagina = $this->consulta($request)->paginate(20);

        return response()->json([
            'data' => $this->envios->lista(collect($pagina->items())),
            'meta' => ['current_page' => $pagina->currentPage(), 'last_page' => $pagina->lastPage(), 'total' => $pagina->total()],
        ]);
    }

    /** "Exportar a Excel" con los mismos filtros de la lista. */
    public function exportar(Request $request): BinaryFileResponse
    {
        $ruta = Storage::disk('local')->path('exportes/'.Str::uuid().'.xlsx');
        @mkdir(dirname($ruta), 0775, true);
        $writer = new Writer;
        $writer->openToFile($ruta);
        $columnas = ['Guía', 'Fecha', 'Destinatario', 'Destino', 'Servicio', 'Piezas', 'Estado', 'Fecha estimada', 'Entregada', 'Total (Bs)'];
        $writer->addRow(Row::fromValuesWithStyle($columnas, new Style(fontBold: true)));
        $this->consulta($request)->chunk(500, function ($guias) use ($writer) {
            foreach ($guias as $g) {
                $r = $this->envios->resumen($g);
                $writer->addRow(Row::fromValues([$r['numero'], $r['creada_en'], $r['destinatario'], $r['destino'], $r['servicio'], $r['piezas'],
                    $r['estado']['nombre'], $r['fecha_estimada'], $r['entregada_en'], $r['total']]));
            }
        });
        $writer->close();

        return response()->download($ruta, 'mis-envios-'.now()->format('Ymd-His').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /** CLI-12: detalle (timeline, piezas, prueba de entrega, importes, pagos, facturas y acciones posibles). */
    public function show(Request $request, string $guia): JsonResponse
    {
        return response()->json(['data' => $this->envios->detalle($this->guiaDelCliente($request, $guia))]);
    }

    /** "Descargar constancia de entrega (PDF)". */
    public function constancia(Request $request, string $guia): Response
    {
        $g = $this->guiaDelCliente($request, $guia);
        if ($g->estado !== 'ENT') {
            throw ValidationException::withMessages(['guia' => 'La constancia está disponible cuando el envío se entregó.']);
        }
        $detalle = $this->envios->detalle($g);
        $pdf = Pdf::loadView('pdf.constancia-entrega', ['d' => $detalle, 'guia' => $g, 'empresa' => tenant('name') ?? config('app.name')])->setPaper('a5');

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="constancia-'.$g->numero.'.pdf"']);
    }

    /**
     * Anular (solo antes del recojo, con motivo): sale de su recojo, se anula su QR pendiente y, si era
     * a crédito, se revierte el cargo. Si ya se pagó, hay que pedirlo a la empresa.
     */
    public function anular(Request $request, string $guia): JsonResponse
    {
        $g = $this->guiaDelCliente($request, $guia);
        $d = $request->validate(['motivo' => ['required', 'string', 'max:300']]);
        if (! in_array($g->estado, ['PRE', 'RAS'], true)) {
            throw ValidationException::withMessages(['guia' => 'Solo se anula antes del recojo.']);
        }
        if (Pago::where('guia_id', $g->id)->where('estado', 'CONFIRMADO')->exists()) {
            throw ValidationException::withMessages(['guia' => 'Este envío ya está pagado: pide la anulación a la empresa para que te devuelvan el pago.']);
        }

        DB::transaction(function () use ($g, $d, $request) {
            foreach ($g->piezas()->pluck('id') as $piezaId) {
                $g->eventos()->create(['pieza_id' => $piezaId, 'estado' => 'ANU', 'ocurrido_en' => now(), 'user_id' => $request->user()->id,
                    'descripcion' => 'Anulada por el cliente: '.$d['motivo']]);
            }
            $g->update(['estado' => 'ANU', 'anulada_motivo' => $d['motivo']]);
            $this->sacarDelRecojo($g);
            app(CobrosQr::class)->anular(CobroQr::where('guia_id', $g->id));
            $cargo = CuentaCorrienteMov::where('guia_id', $g->id)->where('tipo', 'CARGO')->sum('importe');
            if ($cargo > 0) {
                CuentaCorrienteMov::create(['cliente_id' => $g->cliente_id, 'tipo' => 'AJUSTE', 'guia_id' => $g->id, 'importe' => -$cargo,
                    'descripcion' => "Anulación de la guía {$g->numero}", 'fecha' => now()]);
            }
        });

        return response()->json(['data' => $this->envios->detalle($g->fresh())]);
    }

    /** "Duplicar envío": los datos para precargar el asistente de pre-guía (no crea nada). */
    public function duplicar(Request $request, string $guia): JsonResponse
    {
        $g = $this->guiaDelCliente($request, $guia)->load(['piezas' => fn ($q) => $q->orderBy('nro_pieza'), 'seguro.items']);

        return response()->json(['data' => [
            'entrega_courier' => $g->direccion_recojo_id ? 'RECOJO' : 'SUCURSAL',
            'recojo' => $g->direccion_recojo_id ? ['direccion_id' => $g->direccion_recojo_id] : null,
            'sucursal_origen_id' => $g->direccion_recojo_id ? null : $g->sucursal_origen_id,
            'destinatario' => array_filter([
                'contacto_id' => $g->contacto_destino_id, 'nombre' => $g->destinatario['nombre'] ?? null,
                'celular' => $g->destinatario['telefono'] ?? null, 'documento' => $g->destinatario['documento'] ?? null,
            ], fn ($v) => $v !== null),
            'entrega' => $g->sucursal_retiro_id ? ['sucursal_id' => $g->sucursal_retiro_id] : array_filter(['direccion_id' => $g->direccion_entrega_id]),
            'piezas' => $g->piezas->map(fn ($p) => array_filter([
                'tipo_embalaje' => $p->tipo_embalaje, 'peso_kg' => (float) $p->peso_kg, 'largo_cm' => $p->largo_cm ? (float) $p->largo_cm : null,
                'ancho_cm' => $p->ancho_cm ? (float) $p->ancho_cm : null, 'alto_cm' => $p->alto_cm ? (float) $p->alto_cm : null, 'descripcion' => $p->descripcion,
            ], fn ($v) => $v !== null))->values(),
            'servicio_id' => $g->servicio_id,
            'monto_cod' => (float) $g->monto_cod ?: null,
            'pago' => ['medio' => in_array($g->medio_pago_previsto, ['QR', 'MENSAJERO', 'POR_COBRAR', 'CREDITO'], true) ? $g->medio_pago_previsto : 'MENSAJERO'],
            'factura' => $g->factura_datos,
        ]]);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function consulta(Request $request)
    {
        $f = $request->validate([
            'filtro' => ['sometimes', Rule::in(EnviosCliente::FILTROS)],
            'q' => ['sometimes', 'string', 'max:100'],
            'desde' => ['sometimes', 'date_format:Y-m-d'],
            'hasta' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $q = $this->envios->conResumen($this->envios->filtrar($this->envios->base($this->cliente($request)), $f['filtro'] ?? 'todos'))
            ->when($f['desde'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', "{$d} 00:00:00"))
            ->when($f['hasta'] ?? null, fn ($q, $h) => $q->where('created_at', '<=', "{$h} 23:59:59"))
            ->when(trim($f['q'] ?? ''), function ($q, $t) {
                $q->where(function ($w) use ($t) {
                    if (ctype_digit($t)) {
                        $w->where('numero', (int) $t);
                    }
                    $w->orWhereRaw("destinatario->>'nombre' ilike ?", ["%{$t}%"]);
                    if ($digitos = preg_replace('/\D/', '', $t)) {
                        $w->orWhereRaw("destinatario->>'telefono' like ?", ["%{$digitos}%"]);
                    }
                });
            });

        return $q->orderByDesc('created_at')->orderByDesc('id');
    }

    /** Sale de su solicitud de recojo; si la solicitud queda vacía, se cancela. */
    private function sacarDelRecojo(Guia $g): void
    {
        foreach ($g->solicitudesRecojo()->get() as $solicitud) {
            DB::table('solicitud_recojo_guia')->where('solicitud_id', $solicitud->id)->where('guia_id', $g->id)->delete();
            if (! DB::table('solicitud_recojo_guia')->where('solicitud_id', $solicitud->id)->exists() && $solicitud->origen !== 'PROGRAMADO'
                && in_array($solicitud->estado, ['PUBLICADA', 'ACEPTADA', 'ASIGNADA'], true)) {
                $solicitud->update(['estado' => 'CANCELADA']);
            } else {
                $solicitud->update(['piezas_estimadas' => max(0, (int) $solicitud->piezas_estimadas - (int) $g->total_piezas)]);
            }
        }
    }

    private function guiaDelCliente(Request $request, string $id): Guia
    {
        abort_unless(Str::isUuid($id), 404);

        return $this->envios->base($this->cliente($request))->findOrFail($id);
    }
}
