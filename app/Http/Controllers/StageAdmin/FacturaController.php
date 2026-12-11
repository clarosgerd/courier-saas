<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Jobs\EnviarFacturaErp;
use App\Models\Cafc;
use App\Models\Factura;
use App\Models\FacturaDetalle;
use App\Models\IntegracionLog;
use App\Support\Calendario\Calendario;
use App\Support\Facturacion\CodigosSin;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\ErpboError;
use App\Support\Facturacion\EstadoSin;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\FacturadorNoDisponible;
use App\Support\Facturacion\RepresentacionGrafica;
use App\Support\Facturacion\VerificadorNit;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * StageADMIN · ADM-13 Facturación ERPbo (admin, cajero). Las facturas se generan solas al cobrar
 * un flete (mostrador / ventanilla) y se envían en cola (`EnviarFacturaErp`); acá se siguen:
 * reintentar las que quedaron con error, corregir datos de una rechazada, ver la respuesta de
 * ERPbo, descargar el PDF y el XML, anular (con el motivo del SIN) y revertir una anulación.
 *
 * Una factura rechazada por NIT inválido (código 994 de ERPbo) se reenvía con `con_excepcion`: el
 * SIN la acepta con código de excepción 1. `verificar-nit` consulta el padrón antes de facturar.
 *
 * Contingencia: si no se pudo facturar en línea y se entregó una factura manual de un talonario CAFC,
 * se registra en la factura (`contingencia`) y se regulariza sola en ERPbo. `meta.sin_fuera_de_linea`
 * avisa cuando el SIN no está en línea.
 *
 * `meta.erp_con_problemas`: hay facturas en cola con error de conexión → la app muestra el banner
 * "Las facturas se encolan y se enviarán automáticamente".
 */
#[Group('ADM-13 Facturación ERPbo', weight: 13)]
class FacturaController extends Controller
{
    public const ESTADOS = ['PENDIENTE', 'ENVIADA', 'EMITIDA', 'RECHAZADA', 'ANULADA'];

    /** Motivos de anulación del SIN (catálogo `motivos` de ERPbo). */
    public const MOTIVOS = [1 => 'FACTURA MAL EMITIDA', 2 => 'NOTA DE CREDITO-DEBITO MAL EMITIDA', 3 => 'DATOS DE EMISION INCORRECTOS', 4 => 'FACTURA O NOTA DE CREDITO-DEBITO DEVUELTA'];

    public function index(Request $request, FacturadorElectronico $facturador): JsonResponse
    {
        $filtros = $request->validate([
            'estado' => ['sometimes', Rule::in(self::ESTADOS)],
            'cliente_id' => ['sometimes', 'integer'],
            'desde' => ['sometimes', 'date'],
            'hasta' => ['sometimes', 'date'],
            'q' => ['sometimes', 'string', 'max:60'],
            'sucursal_id' => ['sometimes', 'integer'],
        ]);
        // Roles por sucursal: un cajero limitado ve solo las de sus sucursales (no las de toda la empresa).
        $permitidas = $this->sucursalesPermitidas($request, 'factura.gestionar');
        $base = fn () => Factura::query()->when($permitidas !== null, fn ($q) => $q->whereIn('sucursal_id', $permitidas))
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->where('sucursal_id', $id));

        $pagina = $base()->with(['cliente:id,codigo,nombre', 'guias:id,numero', 'sucursal:id,abreviatura,name'])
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
                'en_cola' => $base()->whereIn('estado', ['PENDIENTE', 'ENVIADA'])->count(),
                'con_error' => $base()->where('estado', 'PENDIENTE')->whereNotNull('ultimo_error')->count(),
                'rechazadas' => $base()->where('estado', 'RECHAZADA')->count(),
                'erp_con_problemas' => Factura::where('estado', 'PENDIENTE')->where('error_tipo', 'CONEXION')->exists(),
                /** El SIN está fuera de línea (última consulta, reciente): las facturas esperan en cola; las manuales se registran como contingencia (CAFC). */
                'sin_fuera_de_linea' => $sinFuera = config('services.facturacion.driver') === 'erpbo' && app(EstadoSin::class)->fueraDeLinea(),
                /** Desde cuándo y qué dijo ERPbo (solo si está fuera de línea). */
                'sin_estado' => $sinFuera ? collect(app(EstadoSin::class)->ultimo())->only(['mensaje', 'desde', 'consultado_en'])->all() : null,
            ],
        ]);
    }

    /** Detalle con la respuesta de ERPbo (JSON en panel). */
    public function show(Request $request, Factura $factura): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'factura.gestionar', $factura->sucursal_id);

        // La app abre el PDF y el XML en otra pestaña con enlaces firmados (sin token).
        $codigos = app(CodigosSin::class);

        return response()->json(['data' => [
            ...$this->json($factura), 'url_pdf' => $factura->urlDocumento(), 'url_xml' => $factura->urlDocumento('xml'), 'erp_respuesta' => $factura->erp_respuesta,
            'tipo_documento' => $factura->tipo_documento, 'complemento' => $factura->complemento, 'correo' => $factura->correo,
            'medio_pago' => $factura->medio_pago, 'id_transaccion' => $factura->id_transaccion, 'codigo_excepcion' => $factura->codigo_excepcion,
            /** Líneas de la factura (las que se mandan a ERPbo). */
            'detalle' => collect($factura->lineas())->map(fn (FacturaDetalle $l) => [
                'nro' => $l->nro, 'concepto' => $l->concepto, 'descripcion' => $codigos->descripcion($l),
                'cantidad' => (float) $l->cantidad, 'precio_unitario' => (float) $l->precio_unitario, 'subtotal' => (float) $l->subtotal,
            ])->values(),
            /** Qué falta configurar para emitirla con ERPbo (vacío si nada; solo con ERPbo activo). */
            'faltantes_sin' => config('services.facturacion.driver') === 'erpbo' && in_array($factura->estado, ['PENDIENTE', 'RECHAZADA'], true)
                ? $codigos->faltantes($factura) : [],
            /** Últimas llamadas a ERPbo por esta factura. */
            'llamadas' => IntegracionLog::where('factura_id', $factura->id)->latest('id')->limit(20)->get()->map(fn (IntegracionLog $l) => [
                'operacion' => $l->operacion, 'ok' => $l->ok, 'http_status' => $l->http_status, 'codigo' => $l->codigo,
                'descripcion' => $l->descripcion, 'ms' => $l->ms, 'fecha' => $l->created_at?->toIso8601String(),
            ])->values(),
        ]]);
    }

    /** Corregir los datos del comprador (NIT/CI, tipo, complemento, razón social, correo) de una factura que todavía no se emitió (rechazada o pendiente). */
    public function update(Request $request, Factura $factura): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'factura.gestionar', $factura->sucursal_id);
        $this->exigirEstado($factura, ['PENDIENTE', 'RECHAZADA'], 'Solo se corrigen facturas que todavía no se emitieron.');
        $factura->update($request->validate([
            'nit_ci' => ['sometimes', 'string', 'max:20'],
            'razon_social' => ['sometimes', 'string', 'max:200'],
            'tipo_documento' => ['sometimes', 'nullable', Rule::exists('tipo_documento', 'codigo')],
            'complemento' => ['sometimes', 'nullable', 'string', 'max:5'],
            'correo' => ['sometimes', 'nullable', 'email', 'max:150'],
        ]));

        return response()->json(['data' => $this->json($factura->fresh())]);
    }

    /**
     * Volver a mandar una pendiente con error o una rechazada (ya corregida). `con_excepcion`: el
     * comprador confirmó un NIT que el SIN no reconoce; sale con código de excepción 1.
     */
    public function reintentar(Request $request, Factura $factura): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'factura.gestionar', $factura->sucursal_id);
        $this->exigirEstado($factura, ['PENDIENTE', 'RECHAZADA'], 'Solo se reintentan facturas pendientes o rechazadas.');
        $d = $request->validate(['con_excepcion' => ['sometimes', 'boolean']]);
        $factura->update(['estado' => 'PENDIENTE', ...($request->has('con_excepcion') ? ['codigo_excepcion' => $d['con_excepcion'] ? 1 : 0] : [])]);
        EnviarFacturaErp::dispatch($factura->id);

        return response()->json(['data' => $this->json($factura->fresh())], 202);
    }

    /**
     * Anular una emitida: se envía la anulación a ERPbo con el motivo del SIN (`codigo_motivo`, ver
     * `motivos-anulacion`; por defecto 1, factura mal emitida) y, si la acepta, queda ANULADA.
     */
    public function anular(Request $request, Factura $factura, FacturadorElectronico $facturador): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'factura.gestionar', $factura->sucursal_id);
        $this->exigirEstado($factura, ['EMITIDA'], 'Solo se anula una factura emitida.');
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'max:200'],
            'codigo_motivo' => ['sometimes', 'integer', Rule::in(array_keys(self::MOTIVOS))],
        ]);
        $codigo = (int) ($datos['codigo_motivo'] ?? 1);

        try {
            $resultado = $facturador->anular($factura, $datos['motivo'], $codigo);
        } catch (FacturadorNoDisponible $e) {
            throw ValidationException::withMessages(['factura' => 'ERPbo no responde, probá de nuevo en unos minutos.']);
        }
        if (! $resultado->aceptada) {
            throw ValidationException::withMessages(['factura' => 'ERPbo rechazó la anulación: '.$resultado->motivoRechazo]);
        }

        $factura->update([
            'estado' => 'ANULADA', 'anulada_en' => now(), 'motivo_anulacion' => $datos['motivo'], 'codigo_motivo_anulacion' => $codigo,
            'erp_respuesta' => [...($factura->erp_respuesta ?? []), 'anulacion' => $resultado->respuesta],
        ]);
        activity()->performedOn($factura)->causedBy($request->user())->event('anulada')->log($datos['motivo']);

        return response()->json(['data' => $this->json($factura->fresh())]);
    }

    /** Deshacer una anulación (anulada por error): si ERPbo la revierte, vuelve a EMITIDA. */
    public function revertirAnulacion(Request $request, Factura $factura, FacturadorElectronico $facturador): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'factura.gestionar', $factura->sucursal_id);
        $this->exigirEstado($factura, ['ANULADA'], 'Solo se revierte una factura anulada.');

        try {
            $resultado = $facturador->revertirAnulacion($factura);
        } catch (FacturadorNoDisponible) {
            throw ValidationException::withMessages(['factura' => 'ERPbo no responde, probá de nuevo en unos minutos.']);
        }
        if (! $resultado->aceptada) {
            throw ValidationException::withMessages(['factura' => 'ERPbo no revirtió la anulación: '.$resultado->motivoRechazo]);
        }

        $factura->update([
            'estado' => 'EMITIDA', 'anulada_en' => null, 'motivo_anulacion' => null, 'codigo_motivo_anulacion' => null,
            'erp_respuesta' => [...($factura->erp_respuesta ?? []), 'reversion' => $resultado->respuesta],
        ]);
        activity()->performedOn($factura)->causedBy($request->user())->event('anulacion_revertida')->log('Anulación revertida');

        return response()->json(['data' => $this->json($factura->fresh())]);
    }

    /** Talonarios CAFC activos, con el próximo número libre (para registrar una factura manual). */
    public function talonariosCafc(Request $request): JsonResponse
    {
        $permitidas = $this->sucursalesPermitidas($request, 'factura.gestionar');

        return response()->json(['data' => Cafc::with('sucursal:id,abreviatura,name')->where('activo', true)
            ->when($permitidas !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('sucursal_id')->orWhereIn('sucursal_id', $permitidas)))
            ->orderBy('codigo')->get()->map->json()->values()]);
    }

    /**
     * Registrar la factura manual de contingencia que se entregó en lugar de esta (no se podía
     * facturar en línea): talonario CAFC, número y cuándo se entregó (`fecha`: sin zona = hora de
     * La Paz). Queda en cola y se regulariza en ERPbo (`api_facturar_cafc`). Se puede corregir
     * mientras no se emitió.
     */
    public function registrarContingencia(Request $request, Factura $factura): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'factura.gestionar', $factura->sucursal_id);
        $this->exigirEstado($factura, ['PENDIENTE', 'RECHAZADA'], 'Solo se registra como contingencia una factura que todavía no se emitió.');
        if ($factura->tipo === 'NOTA_CREDITO') {
            throw ValidationException::withMessages(['factura' => 'Las notas de crédito no se emiten por contingencia.']);
        }
        $d = $request->validate([
            'cafc_id' => ['required', 'integer', Rule::exists('cafc', 'id')->where('activo', true)],
            'numero' => ['required', 'integer', 'min:1'],
            'fecha' => ['required', 'date'],
        ], ['cafc_id.exists' => 'Ese talonario no existe o está desactivado.']);
        $cafc = Cafc::findOrFail($d['cafc_id']);
        if ($cafc->sucursal_id && $factura->sucursal_id && $cafc->sucursal_id !== $factura->sucursal_id) {
            throw ValidationException::withMessages(['cafc_id' => 'Ese talonario es de otra sucursal.']);
        }
        if ($d['numero'] < $cafc->numero_desde || $d['numero'] > $cafc->numero_hasta) {
            throw ValidationException::withMessages(['numero' => "El número tiene que estar entre {$cafc->numero_desde} y {$cafc->numero_hasta}."]);
        }
        $repetida = Factura::where('cafc', $cafc->codigo)->where('numero_cafc', $d['numero'])->whereKeyNot($factura->id)->first();
        if ($repetida) {
            throw ValidationException::withMessages(['numero' => "El número {$d['numero']} de este talonario ya está registrado (factura #{$repetida->id})."]);
        }
        $fecha = Carbon::parse($d['fecha'], Calendario::ZONA)->utc();
        if ($fecha->isAfter(now()->addMinutes(5))) {
            throw ValidationException::withMessages(['fecha' => 'La fecha de la factura manual no puede ser futura.']);
        }

        $factura->update([
            'cafc' => $cafc->codigo, 'numero_cafc' => $d['numero'], 'fecha_cafc' => $fecha,
            'estado' => 'PENDIENTE', 'error_tipo' => null, 'ultimo_error' => null,
        ]);
        activity()->performedOn($factura)->causedBy($request->user())->event('contingencia')->log("Factura manual CAFC {$cafc->codigo} N° {$d['numero']}");
        EnviarFacturaErp::dispatch($factura->id);

        return response()->json(['data' => $this->json($factura->fresh())]);
    }

    /** Quitar la contingencia registrada por error (mientras no se emitió): vuelve a emitirse en línea. */
    public function quitarContingencia(Request $request, Factura $factura): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'factura.gestionar', $factura->sucursal_id);
        $this->exigirEstado($factura, ['PENDIENTE', 'RECHAZADA'], 'La factura ya se emitió: no se puede quitar la contingencia.');
        $factura->update(['cafc' => null, 'numero_cafc' => null, 'fecha_cafc' => null]);

        return response()->json(['data' => $this->json($factura->fresh())]);
    }

    /** Motivos de anulación del SIN (los del catálogo de ERPbo si la empresa lo tiene configurado). */
    public function motivos(): JsonResponse
    {
        $motivos = collect(self::MOTIVOS)->map(fn (string $d, int $c) => ['codigo' => $c, 'descripcion' => $d])->values();
        try {
            if (config('services.facturacion.driver') === 'erpbo' && ($erp = ErpboCliente::deEmpresa())) {
                $motivos = collect($erp->catalogo('motivos'))->map(fn ($m) => ['codigo' => (int) $m['codigo'], 'descripcion' => $m['descripcion']])
                    ->sortBy('codigo')->values();
            }
        } catch (FacturadorNoDisponible|ErpboError) {
            // sin ERPbo, los del SIN de siempre
        }

        return response()->json(['data' => $motivos]);
    }

    /** Verifica un NIT en el padrón del SIN: VALIDO, INVALIDO o NO_DISPONIBLE (con el mensaje para mostrar). */
    public function verificarNit(Request $request, VerificadorNit $verificador): JsonResponse
    {
        $d = $request->validate(['nit' => ['required', 'string', 'max:20']]);

        return response()->json(['data' => $verificador->verificar($d['nit'])]);
    }

    /** PDF de la factura (representación gráfica, armada con lo que devolvió ERPbo). */
    #[Response(200, description: 'El PDF de la factura (404 si todavía no se emitió).', mediaType: 'application/pdf', type: 'string', format: 'binary')]
    public function pdf(Request $request, Factura $factura, RepresentacionGrafica $grafica): SymfonyResponse|JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'factura.gestionar', $factura->sucursal_id);
        if ($factura->erp_url_pdf) {
            return redirect()->away($factura->erp_url_pdf);
        }
        if (! $grafica->disponible($factura)) {
            return response()->json(['message' => 'La factura todavía no fue emitida.'], 404);
        }

        return $grafica->pdf($factura);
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
            'sucursal' => $f->sucursal ? ['id' => $f->sucursal->id, 'abreviatura' => $f->sucursal->abreviatura] : null,
            'nit_ci' => $f->nit_ci,
            'razon_social' => $f->razon_social,
            'importe' => (float) $f->importe_total,
            'estado' => $f->estado,
            'numero' => $f->erp_numero,
            'cuf' => $f->erp_cuf,
            'tiene_pdf' => (bool) $f->erp_url_pdf || (in_array($f->estado, ['EMITIDA', 'ANULADA'], true) && filled($f->erp_cuf)),
            'intentos' => $f->intentos,
            'ultimo_error' => $f->ultimo_error,
            /** Por qué quedó sin emitir: CONEXION (ERPbo no responde, se reintenta solo), CONFIGURACION (falta configurar algo), RECHAZO o INTERNO. */
            'error_tipo' => $f->error_tipo,
            'emitida_en' => $f->emitida_en?->toIso8601String(),
            'anulada_en' => $f->anulada_en?->toIso8601String(),
            'motivo_anulacion' => $f->motivo_anulacion,
            'codigo_motivo_anulacion' => $f->codigo_motivo_anulacion,
            /** Con código de excepción 1 (NIT que el SIN no reconoce, confirmado por el comprador). */
            'con_excepcion' => (int) $f->codigo_excepcion === 1,
            /** La rechazó ERPbo por NIT inválido: se puede reenviar con excepción. */
            'nit_invalido' => $f->estado === 'RECHAZADA' && (int) ($f->erp_respuesta['CODIGO'] ?? 0) === 994,
            /** Factura manual de contingencia (talonario CAFC) que se regulariza en ERPbo; null si se emite en línea. */
            'contingencia' => $f->cafc ? ['cafc' => $f->cafc, 'numero' => $f->numero_cafc, 'fecha' => $f->fecha_cafc?->toIso8601String()] : null,
            'fecha' => $f->created_at?->toIso8601String(),
        ];
    }
}
