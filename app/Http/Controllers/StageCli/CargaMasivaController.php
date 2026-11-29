<?php

namespace App\Http\Controllers\StageCli;

use App\Jobs\ProcesarCargaMasiva;
use App\Models\Branch;
use App\Models\CargaMasiva;
use App\Models\CargaMasivaFila;
use App\Models\CobroQr;
use App\Models\Direccion;
use App\Models\Servicio;
use App\Support\Cli\CargaMasivaCliente;
use App\Support\Cli\LibretaCliente;
use App\Support\Cli\PreGuiaCliente;
use App\Support\Clientes\CreditoCliente;
use App\Support\Pagos\CobrosQr;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * StageCLI · CLI-13 Carga masiva desde Excel (escritorio).
 *
 * 1. `GET /cli/cargas-masivas/plantilla` y subir el archivo (`POST /cli/cargas-masivas`, multipart).
 * 2. Validación: cada fila VALIDA (✓), ADVERTENCIA (⚠, se crea igual) o ERROR (✕, con su mensaje);
 *    `?solo_errores=1`; corregir una celda (`PATCH .../filas/{fila}`) o quitar la fila.
 * 3. Resumen ("120 guías válidas · Bs 4.380,00"), elegir recojo y pago y confirmar: las guías se
 *    crean en segundo plano (la app muestra el avance con `creadas`/`a_crear`) y al terminar las
 *    etiquetas salen en un solo PDF.
 *
 * Pago de la carga: al mensajero en el recojo, por cobrar al destinatario o a crédito (el QR es
 * por guía: para pagar con QR, usar el envío individual).
 */
#[Group('CLI-13 Carga masiva', weight: 13)]
class CargaMasivaController extends CliController
{
    public function __construct(private CargaMasivaCliente $cargas) {}

    /** Descargar la plantilla Excel (hoja "Envíos" con un ejemplo y hoja "Códigos"). */
    public function plantilla(Request $request): BinaryFileResponse
    {
        return response()->download($this->cargas->plantilla($this->cliente($request)), 'plantilla-carga-masiva.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    public function index(Request $request): JsonResponse
    {
        $lista = CargaMasiva::where('cliente_id', $this->cliente($request)->id)->latest('id')->limit(50)->get();

        return response()->json(['data' => $lista->map(fn (CargaMasiva $c) => $this->json($c))->values()]);
    }

    #[BodyParameter('archivo', type: 'string', format: 'binary', description: 'La plantilla completa: XLSX o CSV, hasta 5 MB y 500 filas.', required: true)]
    #[BodyParameter('direccion_recojo_id', type: 'int|null', description: 'De dónde se recoge (dirección propia que sirve para recojo). Default: la predeterminada.')]
    #[BodyParameter('sucursal_origen_id', type: 'int|null', description: 'O la sucursal donde las deja.')]
    #[BodyParameter('servicio_id', type: 'int|null', description: 'Servicio para las filas que no lo indican.')]
    public function store(Request $request, LibretaCliente $libreta): JsonResponse
    {
        $d = $request->validate([
            'archivo' => ['required', 'file', 'max:5120', 'mimes:xlsx,csv,txt'],
            'direccion_recojo_id' => ['nullable', 'integer'],
            'sucursal_origen_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('activa', true)],
            'servicio_id' => ['nullable', 'integer'],
        ]);
        $cliente = $this->cliente($request);
        [$direccion, $sucursal] = $this->origen($cliente, $libreta, $d);
        $servicio = $this->servicio($cliente, $d['servicio_id'] ?? null);

        $archivo = $request->file('archivo');
        $extension = strtolower($archivo->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx';
        $carga = new CargaMasiva([
            'cliente_id' => $cliente->id, 'cliente_usuario_id' => $this->clienteUsuario($request)->id,
            'archivo' => mb_substr($archivo->getClientOriginalName(), 0, 200), 'estado' => 'BORRADOR',
            'direccion_recojo_id' => $direccion?->id, 'sucursal_origen_id' => $sucursal?->id, 'servicio_id' => $servicio?->id,
        ]);
        $this->cargas->cargar($carga, $archivo->getRealPath(), $extension);

        return response()->json(['data' => $this->detalle($carga->fresh(), false)], 201);
    }

    #[QueryParameter('solo_errores', type: 'bool', description: 'Filtro "Solo errores".')]
    public function show(Request $request, int $carga): JsonResponse
    {
        $request->validate(['solo_errores' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $this->detalle($this->carga($request, $carga), $request->boolean('solo_errores'))]);
    }

    /** Cambiar el origen o el servicio por defecto de la carga (vuelve a validar todo). */
    #[BodyParameter('direccion_recojo_id', type: 'int|null')]
    #[BodyParameter('sucursal_origen_id', type: 'int|null')]
    #[BodyParameter('servicio_id', type: 'int|null')]
    public function update(Request $request, LibretaCliente $libreta, int $carga): JsonResponse
    {
        $c = $this->editable($request, $carga);
        $d = $request->validate([
            'direccion_recojo_id' => ['nullable', 'integer'], 'sucursal_origen_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('activa', true)],
            'servicio_id' => ['nullable', 'integer'],
        ]);
        $cliente = $this->cliente($request);
        if (array_key_exists('direccion_recojo_id', $d) || array_key_exists('sucursal_origen_id', $d)) {
            [$direccion, $sucursal] = $this->origen($cliente, $libreta, $d);
            $c->fill(['direccion_recojo_id' => $direccion?->id, 'sucursal_origen_id' => $sucursal?->id]);
        }
        if (array_key_exists('servicio_id', $d)) {
            $c->servicio_id = $this->servicio($cliente, $d['servicio_id'])?->id;
        }
        $c->save();
        $this->cargas->revalidar($c->fresh());

        return response()->json(['data' => $this->detalle($c->fresh(), false)]);
    }

    /** Corregir celdas de una fila (edición en línea): se vuelve a validar. */
    #[BodyParameter('datos', type: 'array<string, string|null>', description: 'Celdas a cambiar por su clave (destinatario, celular, ciudad, direccion, referencia, lat, lng, peso_kg…).', required: true)]
    public function corregirFila(Request $request, int $carga, int $fila): JsonResponse
    {
        $c = $this->editable($request, $carga);
        $d = $request->validate(['datos' => ['required', 'array'], 'datos.*' => ['nullable', 'string', 'max:300']]);
        $f = CargaMasivaFila::where('carga_id', $c->id)->findOrFail($fila);

        return response()->json(['data' => [
            'fila' => CargaMasivaCliente::filasJson(collect([$this->cargas->corregir($c, $f, $d['datos'])]))[0],
            'resumen' => $this->cargas->resumen($c),
        ]]);
    }

    /** Quitar una fila de la carga. */
    public function quitarFila(Request $request, int $carga, int $fila): JsonResponse
    {
        $c = $this->editable($request, $carga);
        CargaMasivaFila::where('carga_id', $c->id)->findOrFail($fila)->delete();
        $c->update(['total_filas' => $c->filas()->count()]);

        return response()->json(['data' => ['resumen' => $this->cargas->resumen($c->fresh())]]);
    }

    /** Paso 3: confirmar y crear las guías (en segundo plano). */
    #[BodyParameter('recojo', type: 'array{fecha?: string, desde?: string, hasta?: string, programado?: bool, nota?: string}', description: 'Con dirección de recojo: fecha y horario (de `GET /cli/recojo/opciones`).')]
    #[BodyParameter('pago', type: "'MENSAJERO'|'POR_COBRAR'|'CREDITO'", required: true)]
    #[BodyParameter('factura', type: 'array{nit_ci?: string, razon_social?: string}|null')]
    #[BodyParameter('imprime_mensajero', type: 'bool', description: '"No tengo impresora": el mensajero lleva las etiquetas.')]
    public function confirmar(Request $request, PreGuiaCliente $preguias, int $carga): JsonResponse
    {
        $c = $this->editable($request, $carga);
        $d = $request->validate([
            'recojo' => ['nullable', 'array'],
            'recojo.fecha' => ['nullable', 'date_format:Y-m-d'], 'recojo.desde' => ['nullable', 'date_format:H:i'], 'recojo.hasta' => ['nullable', 'date_format:H:i'],
            'recojo.programado' => ['nullable', 'boolean'], 'recojo.nota' => ['nullable', 'string', 'max:500'],
            /** QR: un solo QR para pagar todas las guías cuando terminen de crearse (`POST .../qr`). */
            'pago' => ['required', Rule::in(['QR', 'MENSAJERO', 'POR_COBRAR', 'CREDITO'])],
            /** "Declaro que el contenido es veraz": obligatorio si hay filas aseguradas. */
            'declaracion_seguro' => ['sometimes', 'boolean'],
            'factura' => ['nullable', 'array'], 'factura.nit_ci' => ['nullable', 'string', 'max:20'], 'factura.razon_social' => ['nullable', 'string', 'max:200'],
            'imprime_mensajero' => ['nullable', 'boolean'],
        ]);
        $resumen = $this->cargas->resumen($c);
        if ($resumen['a_crear'] === 0) {
            throw ValidationException::withMessages(['carga' => 'No hay filas válidas para crear: corregí los errores.']);
        }
        if ($resumen['aseguradas'] > 0 && ! $request->boolean('declaracion_seguro')) {
            throw ValidationException::withMessages(['declaracion_seguro' => 'Hay envíos asegurados: confirmá "Declaro que el contenido es veraz".']);
        }
        $cliente = $this->cliente($request);
        if ($d['pago'] === 'CREDITO') {
            if (! $this->clienteUsuario($request)->puede_credito) {
                throw ValidationException::withMessages(['pago' => 'Tu usuario no puede enviar a la cuenta corriente de la empresa.']);
            }
            CreditoCliente::exigir($cliente, $resumen['total'], 'pago');
        }
        // El horario de recojo se valida una vez para toda la carga (mismas reglas que la pre-guía).
        if ($c->direccion_recojo_id) {
            $direccion = $c->direccionRecojo;
            $primera = $preguias->primeraFecha();
            $fecha = $d['recojo']['fecha'] ?? $primera['fecha'];
            $ofrecido = ! empty($d['recojo']['programado'])
                ? $preguias->opcionesRecojo($cliente, $direccion, $fecha)['recojo_programado'] !== null
                : ($fecha >= $primera['fecha'] && ! empty($d['recojo']['desde']) && ! empty($d['recojo']['hasta'])
                    && collect($preguias->opcionesRecojo($cliente, $direccion, $fecha)['horarios'])->contains(fn ($h) => $h['desde'] <= $d['recojo']['desde'] && $h['hasta'] >= $d['recojo']['hasta']));
            if (! $ofrecido) {
                throw ValidationException::withMessages(['recojo' => 'Elegí un horario de recojo disponible.']);
            }
            $d['recojo']['fecha'] = $fecha;
        }

        $c->update(['estado' => 'PROCESANDO', 'confirmacion' => $d, 'confirmada_en' => now()->format('Y-m-d H:i:s')]);
        ProcesarCargaMasiva::dispatch($c->id);

        return response()->json(['data' => $this->json($c->fresh())], 202);
    }

    /** Descartar una carga sin confirmar. */
    /**
     * Pago QR de toda la carga: un solo QR por lo que falta pagar de sus guías (cuando ya se crearon).
     * Al pagarse, cada guía queda pagada y se emite una factura agrupada. Para el estado:
     * `GET .../qr`; para probar con el proveedor simulado: `POST /cli/pagos-qr/{codigo}/simular-pago`.
     */
    public function nuevoQr(Request $request, CobrosQr $cobros, int $carga): JsonResponse
    {
        $c = $this->carga($request, $carga);
        if (($c->confirmacion['pago'] ?? null) !== 'QR') {
            throw ValidationException::withMessages(['carga' => 'Esta carga no se paga con QR.']);
        }
        if ($c->estado !== 'COMPLETADA') {
            throw ValidationException::withMessages(['carga' => 'Las guías todavía se están creando: esperá a que termine.']);
        }
        $monto = $this->cargas->qrPendiente($c);
        if ($monto <= 0) {
            throw ValidationException::withMessages(['carga' => 'La carga ya está pagada.']);
        }
        $qr = $cobros->emitir($this->cliente($request), null, 'CARGA', $monto, $this->clienteUsuario($request), $c->id);

        return response()->json(['data' => CobrosQr::json($qr) + ['guias' => $this->cargas->guiasQrPendientes($c)->count()]], 201);
    }

    /** Estado del QR de la carga ("Esperando pago…" → "Pago recibido"). */
    public function qr(Request $request, CobrosQr $cobros, int $carga): JsonResponse
    {
        $c = $this->carga($request, $carga);
        $qr = CobroQr::where('carga_masiva_id', $c->id)->latest('id')->firstOrFail();

        return response()->json(['data' => CobrosQr::json($cobros->actualizar($qr)) + ['pendiente' => $this->cargas->qrPendiente($c->fresh())]]);
    }

    public function destroy(Request $request, int $carga): JsonResponse
    {
        $this->editable($request, $carga)->update(['estado' => 'CANCELADA']);

        return response()->json(['message' => 'Carga descartada.']);
    }

    /** Las etiquetas de todas las guías creadas, en un solo PDF. */
    public function etiquetas(Request $request, int $carga): Response
    {
        $c = $this->carga($request, $carga);
        if ($c->estado !== 'COMPLETADA' || ! $c->etiquetas_path || ! Storage::disk('local')->exists($c->etiquetas_path)) {
            throw ValidationException::withMessages(['carga' => $c->estado === 'PROCESANDO' ? 'Las guías se están creando: esperá a que termine.' : 'Esta carga no tiene etiquetas.']);
        }

        return response(Storage::disk('local')->get($c->etiquetas_path), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="etiquetas-carga-'.$c->id.'.pdf"',
        ]);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function json(CargaMasiva $c): array
    {
        $resumen = $this->cargas->resumen($c);

        return [
            'id' => $c->id, 'archivo' => $c->archivo,
            /** BORRADOR (revisando), PROCESANDO (creando guías), COMPLETADA o CANCELADA. */
            'estado' => $c->estado,
            'origen' => ['direccion_recojo_id' => $c->direccion_recojo_id, 'sucursal_origen_id' => $c->sucursal_origen_id],
            'servicio_id' => $c->servicio_id,
            'resumen' => $resumen,
            /** Barra de progreso: `creadas` (y `fallidas`) de `resumen.a_crear`. */
            'progreso' => ['creadas' => $c->creadas, 'fallidas' => $c->fallidas, 'total' => $c->estado === 'BORRADOR' ? $resumen['a_crear'] : $c->creadas + $c->fallidas + ($c->estado === 'PROCESANDO' ? $c->filas()->whereIn('estado', ['VALIDA', 'ADVERTENCIA'])->whereNull('guia_id')->whereNull('error_creacion')->count() : 0)],
            'tiene_etiquetas' => (bool) $c->etiquetas_path,
            'creada_en' => $c->created_at?->toIso8601String(),
            'terminada_en' => $c->terminada_en ? substr((string) $c->getRawOriginal('terminada_en'), 0, 16) : null,
        ];
    }

    private function detalle(CargaMasiva $c, bool $soloErrores): array
    {
        $filas = $c->filas()->with('guia:id,numero')->when($soloErrores, fn ($q) => $q->where(fn ($w) => $w->where('estado', 'ERROR')->orWhereNotNull('error_creacion')))
            ->orderBy('nro_fila')->get();

        return [...$this->json($c), 'columnas' => collect(CargaMasivaCliente::COLUMNAS)->map(fn ($v, $k) => ['clave' => $k, 'titulo' => $v[0], 'obligatoria' => $v[1]])->values(),
            'filas' => CargaMasivaCliente::filasJson($filas)];
    }

    private function carga(Request $request, int $id): CargaMasiva
    {
        return CargaMasiva::where('cliente_id', $this->cliente($request)->id)->findOrFail($id);
    }

    private function editable(Request $request, int $id): CargaMasiva
    {
        $c = $this->carga($request, $id);
        if ($c->estado !== 'BORRADOR') {
            throw ValidationException::withMessages(['carga' => 'Esta carga ya no se puede modificar.']);
        }

        return $c;
    }

    /** @return array{0: Direccion|null, 1: Branch|null} */
    private function origen($cliente, LibretaCliente $libreta, array $d): array
    {
        if (! empty($d['sucursal_origen_id'])) {
            return [null, Branch::find($d['sucursal_origen_id'])];
        }
        $q = $libreta->consulta($cliente)->where('sirve_recojo', true);
        $direccion = ! empty($d['direccion_recojo_id']) ? $q->find($d['direccion_recojo_id']) : $q->orderByDesc('predeterminada')->orderBy('id')->first();
        if (! $direccion) {
            throw ValidationException::withMessages(['direccion_recojo_id' => 'Elegí una de tus direcciones de recojo o la sucursal donde vas a dejar los envíos.']);
        }

        return [$direccion, null];
    }

    private function servicio($cliente, ?int $id): ?Servicio
    {
        if (! $id) {
            return null;
        }

        return Servicio::paraCliente($cliente)->find($id) ?? throw ValidationException::withMessages(['servicio_id' => 'Ese servicio no está disponible para tu cuenta.']);
    }
}
