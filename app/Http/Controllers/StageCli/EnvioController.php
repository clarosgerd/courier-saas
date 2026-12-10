<?php

namespace App\Http\Controllers\StageCli;

use App\Actions\CreateGuiaAction;
use App\Jobs\GenerateGuiaLabel;
use App\Models\CobroQr;
use App\Models\Guia;
use App\Models\SolicitudRecojo;
use App\Support\Cli\LibretaCliente;
use App\Support\Cli\PreGuiaCliente;
use App\Support\Envios\ReglasTransporte;
use App\Support\Pagos\CobrosQr;
use App\Support\Pagos\Cupones;
use App\Support\Pagos\SaldoFavor;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * StageCLI · CLI-05 a CLI-09: la pre-guía (asistente de 4 pasos), su pago con QR, las etiquetas y la
 * guía electrónica. Ver `PreGuiaCliente` para las reglas.
 *
 * - `POST /cli/envios/validar`: mismo body que confirmar, no crea nada (tarifa recalculada y errores).
 * - `POST /cli/envios`: confirma. Mandar `Idempotency-Key` para no duplicar el envío si se reintenta.
 *   Con pago QR devuelve el QR (vence a los 10 minutos): la app consulta `GET /cli/envios/{guia}/qr`
 *   hasta "Pago recibido"; vencido, `POST` genera otro.
 */
#[Group('CLI-05/09 Pre-guía', weight: 5)]
class EnvioController extends CliController
{
    public function __construct(private PreGuiaCliente $preguias, private CobrosQr $cobros) {}

    /** Paso 1: horarios de recojo de una dirección para un día (y el primer día disponible). */
    #[QueryParameter('direccion_id', type: 'int', description: 'Dirección propia que sirve para recojo.', required: true)]
    #[QueryParameter('fecha', type: 'string', description: 'YYYY-MM-DD (default: el primer día disponible).')]
    public function opcionesRecojo(Request $request, LibretaCliente $libreta): JsonResponse
    {
        $d = $request->validate(['direccion_id' => ['required', 'integer'], 'fecha' => ['sometimes', 'date_format:Y-m-d']]);
        $cliente = $this->cliente($request);
        $direccion = $libreta->consulta($cliente)->where('sirve_recojo', true)->find($d['direccion_id'])
            ?? throw ValidationException::withMessages(['direccion_id' => 'Elige una de tus direcciones de recojo.']);
        $primera = $this->preguias->primeraFecha();
        $fecha = max($d['fecha'] ?? $primera['fecha'], $primera['fecha']);

        return response()->json(['data' => [
            'primera_fecha' => $primera['fecha'],
            /** Línea de ayuda cuando ya pasó la hora de corte. */
            'aviso_corte' => $primera['motivo'],
            ...$this->preguias->opcionesRecojo($cliente, $direccion, $fecha),
        ]]);
    }

    /** Validar los pasos sin crear nada: devuelve la tarifa recalculada (panel "Tu tarifa") o los errores. */
    public function validar(Request $request): JsonResponse
    {
        $d = $this->validarEnvio($request);
        $cliente = $this->cliente($request);
        $p = $this->preguias->preparar($cliente, $this->clienteUsuario($request), $d);

        return response()->json(['data' => [
            'cotizacion' => $p['cotizacion'],
            'modalidad_pago' => $p['modalidad'],
            'recojo' => $p['recojo'],
            /** Con `pago.cupon`: lo que cubre, lo que queda por pagar con el otro medio y el saldo que le queda al cupón. */
            'cupon' => ! empty($d['pago']['cupon']) ? app(Cupones::class)->previsualizar($d['pago']['cupon'], (float) $p['cotizacion']['total'], $cliente->id,
                (int) $d['servicio_id'], $p['cotizacion']['peso_tarifable_kg'] ?? null) : null,
        ]]);
    }

    #[BodyParameter('entrega_courier', type: "'RECOJO'|'SUCURSAL'", description: '"Recójanlo en mi dirección" o "Lo llevo a una sucursal".', required: true)]
    #[BodyParameter('recojo', type: 'array{direccion_id: int, fecha?: string, desde?: string, hasta?: string, programado?: bool, nota?: string}', description: 'Con RECOJO: dirección propia, fecha YYYY-MM-DD y horario HH:MM (de `GET /cli/recojo/opciones`), o `programado: true` para sumarlo al recojo fijo de ese día.')]
    #[BodyParameter('sucursal_origen_id', type: 'int', description: 'Con SUCURSAL: donde lo deja.')]
    #[BodyParameter('remitente', type: 'array{nombre?: string, celular?: string}', description: 'Por defecto, el usuario de la sesión.')]
    #[BodyParameter('destinatario', type: 'array{contacto_id?: int, nombre?: string, celular?: string, documento?: string, empresa?: string, email?: string, guardar?: bool}', description: 'Frecuente (`contacto_id`) o nuevo (se guarda en la libreta salvo `guardar: false`). CI obligatorio si va asegurado.', required: true)]
    #[BodyParameter('entrega', type: 'array{direccion_id?: int, direccion?: array<string, mixed>, guardar_direccion?: bool, sucursal_id?: int, ventana?: array{fecha: string, desde: string, hasta: string}}', description: 'Dirección de la libreta, una nueva (mismos campos que la libreta) o la sucursal donde retira. `ventana`: horario de entrega (mínimo 1 hora).', required: true)]
    #[BodyParameter('piezas', type: 'list<array{tipo_embalaje?: string, peso_kg: float, largo_cm?: float, ancho_cm?: float, alto_cm?: float, descripcion?: string}>', required: true)]
    #[BodyParameter('servicio_id', type: 'int', required: true)]
    #[BodyParameter('seguro', type: 'array{categoria: string, valor_asegurado: float, contenido: string, declaracion: bool, items?: list<array{articulo: string, marca?: string, modelo: string, serie_imei: string, estado: string, cantidad?: int, valor_unitario: float}>}|null', description: 'ELECTRONICO (con artículos), FRAGIL o GENERAL; `declaracion`: "Declaro que el contenido es veraz".')]
    #[BodyParameter('monto_cod', type: 'float|null', description: 'Contra entrega: lo que se cobra al destinatario por la mercadería.')]
    #[BodyParameter('permite_cambios', type: 'bool', description: '"Permitir que el destinatario cambie fecha o lugar" (default sí; no aplica si va asegurado).')]
    #[BodyParameter('pago', type: "array{medio: 'QR'|'MENSAJERO'|'POR_COBRAR'|'CREDITO', cupon?: string|null, saldo_favor?: bool}", description: '`cupon` y `saldo_favor` (con QR o MENSAJERO): pagan con un cupón y con el saldo a favor; lo que no cubren, con el medio elegido.', required: true)]
    #[BodyParameter('factura', type: 'array{nit_ci?: string, razon_social?: string}|null')]
    #[BodyParameter('imprime_mensajero', type: 'bool', description: '"No tengo impresora: el mensajero las imprime".')]
    public function crear(Request $request): JsonResponse
    {
        $d = $this->validarEnvio($request);
        $cliente = $this->cliente($request);
        $usuario = $this->clienteUsuario($request);
        try {
            // Con cupón, la guía y su uso van juntos: si el cupón no sirve, no queda la guía.
            $guia = DB::transaction(function () use ($cliente, $usuario, $d) {
                $guia = $this->preguias->confirmar($cliente, $usuario, $d);
                if (! empty($d['pago']['cupon'])) {
                    app(Cupones::class)->aplicar($d['pago']['cupon'], $guia, null, $guia->sucursal_origen_id, $d['factura'] ?? null);
                }
                // Saldo a favor: paga lo que quedó (hasta lo que tenga); el resto, con el medio elegido.
                if (! empty($d['pago']['saldo_favor'])) {
                    app(SaldoFavor::class)->aplicar($guia, null, $guia->sucursal_origen_id);
                }

                return $guia;
            });
        } catch (QueryException $e) {
            // Reglas que vive la base (ventanas de recojo, dirección habilitada): 422 con su mensaje.
            if (preg_match('/ERROR:\s+(.+?)(\n|CONTEXT|\(SQL)/s', $e->getMessage(), $m) && str_contains($e->getMessage(), 'P0001')) {
                throw ValidationException::withMessages(['recojo' => trim($m[1])]);
            }
            throw $e;
        }

        $resto = $this->porPagar($guia);
        $qr = $guia->medio_pago_previsto === 'QR' && $resto > 0 ? $this->cobros->emitirSiSePuede($cliente, $guia, 'GUIA', $resto, $usuario) : null;

        return response()->json(['data' => $this->confirmacion($guia->fresh(), $qr)], 201);
    }

    /** El QR de pago de una guía (estado al día: ESPERANDO, PAGADO, VENCIDO). */
    public function qr(Request $request, string $guia): JsonResponse
    {
        $g = $this->guiaDelCliente($request, $guia);
        $cobro = CobroQr::where('guia_id', $g->id)->where('estado', '<>', 'ANULADO')->latest('id')->first();
        abort_unless($cobro, 404, 'Esta guía no tiene un QR de pago.');

        return response()->json(['data' => CobrosQr::json($this->cobros->actualizar($cobro))]);
    }

    /** Generar el QR de pago de una guía (el anterior vencido o sin usar se anula). */
    public function nuevoQr(Request $request, string $guia): JsonResponse
    {
        $g = $this->guiaDelCliente($request, $guia);
        if (CobroQr::where('guia_id', $g->id)->where('estado', 'PAGADO')->exists() || $this->porPagar($g) <= 0) {
            throw ValidationException::withMessages(['guia' => 'Esta guía ya está pagada.']);
        }
        if ($g->modalidad_pago === 'COLLECT' || $g->modalidad_pago === 'CREDITO' || in_array($g->estado, ['ANU', 'ENT'], true)) {
            throw ValidationException::withMessages(['guia' => 'Esta guía no se paga con QR.']);
        }
        $cobro = $this->cobros->emitir($this->cliente($request), $g, 'GUIA', $this->porPagar($g), $this->clienteUsuario($request));
        $g->update(['medio_pago_previsto' => 'QR']);

        return response()->json(['data' => CobrosQr::json($cobro)], 201);
    }

    /** Solo con el proveedor simulado (desarrollo y pruebas): da por pagado un QR, como el aviso del banco. */
    public function simularPago(Request $request, string $codigo): JsonResponse
    {
        abort_unless(config('services.qr.driver') === 'simulado' && ! app()->isProduction(), 404);
        $cobro = CobroQr::where('cliente_id', $this->cliente($request)->id)->where('codigo', $codigo)->firstOrFail();
        if ($cobro->estado !== 'ESPERANDO') {
            throw ValidationException::withMessages(['codigo' => "Este QR está {$cobro->estado}."]);
        }

        return response()->json(['data' => CobrosQr::json($this->cobros->confirmar($cobro, 'SIM-'.strtoupper(substr(str_replace('-', '', $codigo), 0, 10))))]);
    }

    /** CLI-09: etiquetas 10×15 cm, una página por pieza (PDF). */
    public function etiquetas(Request $request, string $guia): Response
    {
        $g = $this->guiaDelCliente($request, $guia);
        if (! $g->label_path || ! Storage::disk('local')->exists($g->label_path)) {
            GenerateGuiaLabel::dispatchSync($g);
            $g->refresh();
        }

        return response(Storage::disk('local')->get($g->label_path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="etiquetas-'.$g->numero.'.pdf"',
        ]);
    }

    /** Guía electrónica en media carta (PDF), con QR a la consulta pública. */
    public function guiaElectronica(Request $request, string $guia): Response
    {
        $g = $this->guiaDelCliente($request, $guia)->load(['piezas' => fn ($q) => $q->orderBy('nro_pieza'), 'servicio', 'ciudadOrigen', 'ciudadDestino', 'cliente']);
        $enlace = $this->seguimiento($g);
        $pdf = Pdf::loadView('pdf.guia-electronica', [
            'guia' => $g,
            'empresa' => tenant('name') ?? config('app.name'),
            'enlace' => $enlace,
            'qr' => 'data:image/svg+xml;base64,'.base64_encode(QrCode::size(140)->generate($enlace)),
        ])->setPaper([0, 0, 396, 612]); // media carta 5,5 × 8,5 in

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="guia-'.$g->numero.'.pdf"',
        ]);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function validarEnvio(Request $request): array
    {
        $deEntrega = fn (string $campo) => "entrega.direccion.{$campo}";

        $v = validator($request->all(), [
            'entrega_courier' => ['required', Rule::in(['RECOJO', 'SUCURSAL'])],
            'recojo' => ['required_if:entrega_courier,RECOJO', 'nullable', 'array'],
            'recojo.direccion_id' => ['required_if:entrega_courier,RECOJO', 'integer'],
            'recojo.fecha' => ['nullable', 'date_format:Y-m-d'],
            'recojo.desde' => ['nullable', 'date_format:H:i'],
            'recojo.hasta' => ['nullable', 'date_format:H:i'],
            'recojo.programado' => ['nullable', 'boolean'],
            'recojo.nota' => ['nullable', 'string', 'max:500'],
            'sucursal_origen_id' => ['required_if:entrega_courier,SUCURSAL', 'nullable', 'integer'],
            'remitente' => ['nullable', 'array'],
            'remitente.nombre' => ['nullable', 'string', 'max:150'],
            'remitente.celular' => ['nullable', 'string', 'max:20'],
            'destinatario' => ['required', 'array'],
            'destinatario.contacto_id' => ['nullable', 'integer'],
            'destinatario.nombre' => ['required_without:destinatario.contacto_id', 'nullable', 'string', 'max:150'],
            'destinatario.celular' => ['required_without:destinatario.contacto_id', 'nullable', 'string', 'regex:/^\+?[\d\s-]{7,20}$/'],
            'destinatario.documento' => ['nullable', 'string', 'max:20'],
            'destinatario.empresa' => ['nullable', 'string', 'max:150'],
            'destinatario.email' => ['nullable', 'email', 'max:255'],
            'destinatario.guardar' => ['nullable', 'boolean'],
            'entrega' => ['required', 'array'],
            'entrega.direccion_id' => ['nullable', 'integer'],
            'entrega.sucursal_id' => ['nullable', 'integer'],
            'entrega.direccion' => ['nullable', 'array'],
            'entrega.guardar_direccion' => ['nullable', 'boolean'],
            ...($request->filled('entrega.direccion') ? LibretaCliente::reglas(true, true, 'entrega.direccion.') : []),
            'entrega.ventana' => ['nullable', 'array'],
            'entrega.ventana.fecha' => ['required_with:entrega.ventana', 'date_format:Y-m-d', 'after_or_equal:today'],
            'entrega.ventana.desde' => ['required_with:entrega.ventana', 'date_format:H:i'],
            'entrega.ventana.hasta' => ['required_with:entrega.ventana', 'date_format:H:i'],
            'piezas' => ['required', 'array', 'list', 'min:1', 'max:'.CreateGuiaAction::MAX_PIEZAS],
            'piezas.*.tipo_embalaje' => ['nullable', 'string', Rule::exists('tipo_embalaje', 'codigo')],
            'piezas.*.peso_kg' => ['required', 'numeric', 'gt:0', 'max:99999'],
            ...ReglasTransporte::reglas(),
            'piezas.*.largo_cm' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'piezas.*.ancho_cm' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'piezas.*.alto_cm' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'piezas.*.descripcion' => ['nullable', 'string', 'max:200'],
            'servicio_id' => ['required', 'integer'],
            'seguro' => ['nullable', 'array'],
            'seguro.categoria' => ['required_with:seguro', Rule::in(['ELECTRONICO', 'FRAGIL', 'GENERAL'])],
            'seguro.valor_asegurado' => ['required_with:seguro', 'numeric', 'min:0.01'],
            'seguro.contenido' => ['required_with:seguro', 'string', 'max:500'],
            ...($request->filled('seguro') ? ['seguro.declaracion' => ['accepted']] : []),
            'seguro.items' => ['required_if:seguro.categoria,ELECTRONICO', 'array'],
            'seguro.items.*.articulo' => ['required', 'string', 'max:40'],
            'seguro.items.*.marca' => ['nullable', 'string', 'max:60'],
            'seguro.items.*.modelo' => ['required', 'string', 'max:80'],
            'seguro.items.*.serie_imei' => ['required', 'string', 'max:60'],
            'seguro.items.*.estado' => ['required', Rule::in(['NUEVO', 'USADO', 'REACONDICIONADO'])],
            'seguro.items.*.cantidad' => ['nullable', 'integer', 'min:1'],
            'seguro.items.*.valor_unitario' => ['required', 'numeric', 'min:0.01'],
            'monto_cod' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'permite_cambios' => ['nullable', 'boolean'],
            'pago' => ['required', 'array'],
            'pago.medio' => ['required', Rule::in(['QR', 'MENSAJERO', 'POR_COBRAR', 'CREDITO'])],
            'pago.cupon' => ['nullable', 'string', 'max:20'],
            /** Usar el saldo a favor (con QR o MENSAJERO). */
            'pago.saldo_favor' => ['sometimes', 'boolean'],
            'factura' => ['nullable', 'array'],
            'factura.nit_ci' => ['nullable', 'string', 'max:20'],
            'factura.razon_social' => ['nullable', 'string', 'max:200'],
            'imprime_mensajero' => ['nullable', 'boolean'],
        ], [
            'seguro.declaracion.accepted' => 'Confirmá que el contenido declarado es veraz.',
        ], [
            $deEntrega('ciudad_id') => 'ciudad', $deEntrega('lat') => 'punto en el mapa', $deEntrega('lng') => 'punto en el mapa',
            $deEntrega('referencia') => 'referencia', $deEntrega('calle') => 'calle',
        ]);
        $v->after(function ($v) use ($request) {
            $e = (array) $request->input('entrega', []);
            if (count(array_filter([! empty($e['direccion_id']), ! empty($e['direccion']), ! empty($e['sucursal_id'])])) !== 1) {
                $v->errors()->add('entrega', 'Indica dónde se entrega: una dirección (de la libreta o nueva) o una sucursal.');
            }
            $vent = $e['ventana'] ?? null;
            if (is_array($vent) && isset($vent['desde'], $vent['hasta']) && strtotime("2000-01-01 {$vent['hasta']}") < strtotime("2000-01-01 {$vent['desde']}") + 3600) {
                $v->errors()->add('entrega.ventana.hasta', 'El horario de entrega tiene que ser de al menos 1 hora.');
            }
            $seguro = $request->input('seguro');
            if (is_array($seguro) && ($seguro['categoria'] ?? null) === 'ELECTRONICO' && is_array($seguro['items'] ?? null)) {
                $suma = collect($seguro['items'])->sum(fn ($i) => (float) ($i['valor_unitario'] ?? 0) * (int) ($i['cantidad'] ?? 1));
                if (abs($suma - (float) ($seguro['valor_asegurado'] ?? 0)) > 0.01) {
                    $v->errors()->add('seguro.valor_asegurado', 'La suma de los artículos (Bs '.number_format($suma, 2, ',', '.').') tiene que ser el valor asegurado.');
                }
            }
            LibretaCliente::validarHorario($v, 'entrega.direccion.');
            if ($request->boolean('pago.saldo_favor') && ! in_array($request->input('pago.medio'), ['QR', 'MENSAJERO'], true)) {
                $v->errors()->add('pago.saldo_favor', 'El saldo a favor se usa al pagar el envío (con QR o al mensajero), no por cobrar ni a crédito.');
            }
            if ($request->filled('pago.cupon') && ! in_array($request->input('pago.medio'), ['QR', 'MENSAJERO'], true)) {
                $v->errors()->add('pago.cupon', 'El cupón se usa al pagar el envío (con QR o al mensajero), no por cobrar ni a crédito.');
            }
        });

        return $v->validate();
    }

    /** Lo que falta pagar del flete (el total menos lo pagado, p. ej. con un cupón). */
    private function porPagar(Guia $g): float
    {
        return round((float) $g->importe_total - (float) DB::table('pago')->where('guia_id', $g->id)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')->sum('importe'), 2);
    }

    private function confirmacion(Guia $g, ?CobroQr $qr): array
    {
        $recojo = $g->direccion_recojo_id
            ? SolicitudRecojo::whereHas('guias', fn ($q) => $q->where('guia.id', $g->id))->latest('id')->first()
            : null;

        return [
            'guia' => [
                'id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado, 'total' => (float) $g->importe_total,
                'modalidad_pago' => $g->modalidad_pago, 'medio_pago' => $g->medio_pago_previsto, 'total_piezas' => (int) $g->total_piezas,
                /** Lo pagado con cupón y lo que queda por pagar con el medio elegido. */
                'pagado_cupon' => (float) DB::table('pago')->where('guia_id', $g->id)->where('medio', 'CUPON')->where('estado', 'CONFIRMADO')->sum('importe'),
                'pagado_saldo_favor' => (float) DB::table('pago')->where('guia_id', $g->id)->where('medio', 'SALDO_FAVOR')->where('estado', 'CONFIRMADO')->sum('importe'),
                'por_pagar' => $this->porPagar($g),
                'imprime_mensajero' => (bool) $g->imprime_mensajero,
            ],
            /** El recojo donde quedó (nuevo o el que ya existía para ese lugar y horario); null si lo deja en sucursal. */
            'recojo' => $recojo ? [
                'solicitud_id' => $recojo->id,
                'desde' => substr((string) $recojo->getRawOriginal('ventana_desde'), 0, 16),
                'hasta' => substr((string) $recojo->getRawOriginal('ventana_hasta'), 0, 16),
                'estado' => $recojo->estado,
            ] : null,
            'qr' => $qr ? CobrosQr::json($qr) : null,
            'enlaces' => [
                'etiquetas' => url("/api/cli/envios/{$g->id}/etiquetas"),
                'guia_electronica' => url("/api/cli/envios/{$g->id}/guia-electronica"),
                /** "Compartir seguimiento por WhatsApp". */
                'seguimiento' => $this->seguimiento($g),
            ],
        ];
    }

    private function seguimiento(Guia $g): string
    {
        return url('/?guia='.urlencode((string) $g->numero));
    }

    /** Guía del cliente de la sesión o 404. */
    private function guiaDelCliente(Request $request, string $id): Guia
    {
        abort_unless(Str::isUuid($id), 404);

        return Guia::where('cliente_id', $this->cliente($request)->id)->findOrFail($id);
    }
}
