<?php

namespace App\Http\Controllers\StageCli;

use App\Models\Guia;
use App\Models\Reclamo;
use App\Models\ReclamoDocumento;
use App\Support\Cli\EnviosCliente;
use App\Support\Reclamos\Reclamos;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * StageCLI · CLI-16 Reclamos: pérdida, daño, demora, faltante de piezas o cobro incorrecto sobre una
 * de sus guías. Fotos y documentos, datos bancarios para el pago, plazo de respuesta y mensajes con
 * el courier. Si la guía va asegurada, el monto asegurado es el tope.
 */
#[Group('CLI-16 Reclamos', weight: 16)]
class ReclamosController extends CliController
{
    public function __construct(private Reclamos $reclamos) {}

    #[QueryParameter('estado', type: "'RECIBIDO'|'EN_REVISION'|'APROBADO'|'RECHAZADO'|'PAGADO'")]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['sometimes', Rule::in(array_keys(Reclamos::ESTADOS))]]);
        $lista = Reclamo::where('cliente_id', $this->cliente($request)->id)->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->orderByDesc('numero')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn (Reclamo $r) => $this->json($r))->values()]);
    }

    #[BodyParameter('guia_id', type: 'string', description: 'La guía (de `GET /cli/envios`).', required: true)]
    #[BodyParameter('tipo', type: "'PERDIDA'|'DANO'|'DEMORA'|'FALTANTE'|'COBRO'", required: true)]
    #[BodyParameter('descripcion', type: 'string', required: true)]
    #[BodyParameter('monto_reclamado', type: 'float|null', description: 'Si la guía va asegurada, hasta el monto asegurado.')]
    #[BodyParameter('fotos', type: 'list<string>', format: 'binary', description: 'Fotos (JPG, PNG, WEBP, hasta 5 MB c/u, máx. 10). Al menos una para daño.')]
    #[BodyParameter('documentos', type: 'list<string>', format: 'binary', description: 'Facturas u otros documentos (PDF o imagen, hasta 10 MB c/u, máx. 5).')]
    #[BodyParameter('datos_bancarios', type: 'array{banco?: string, cuenta?: string, titular?: string, documento?: string}|null', description: 'Para depositar el monto aprobado.')]
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'guia_id' => ['required', 'string'],
            'tipo' => ['required', Rule::in(array_keys(Reclamos::TIPOS))],
            'descripcion' => ['required', 'string', 'max:2000'],
            'monto_reclamado' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'fotos' => ['nullable', 'array', 'max:10'],
            'fotos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'documentos' => ['nullable', 'array', 'max:5'],
            'documentos.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
            'datos_bancarios' => ['nullable', 'array'],
            'datos_bancarios.banco' => ['nullable', 'string', 'max:100'],
            'datos_bancarios.cuenta' => ['nullable', 'string', 'max:40'],
            'datos_bancarios.titular' => ['nullable', 'string', 'max:150'],
            'datos_bancarios.documento' => ['nullable', 'string', 'max:20'],
        ], [], ['descripcion' => 'descripción', 'monto_reclamado' => 'monto reclamado']);
        $cliente = $this->cliente($request);
        $guia = Str::isUuid($d['guia_id']) ? Guia::where('cliente_id', $cliente->id)->find($d['guia_id']) : null;
        abort_unless($guia, 404, 'Esa guía no es tuya.');

        $reclamo = $this->reclamos->presentar($cliente, $this->clienteUsuario($request), $guia, $d, $request->file('fotos', []), $request->file('documentos', []));

        return response()->json(['data' => $this->json($reclamo, true)], 201);
    }

    public function show(Request $request, int $reclamo): JsonResponse
    {
        return response()->json(['data' => $this->json($this->delCliente($request, $reclamo), true)]);
    }

    /** Escribirle al courier (y adjuntar). */
    #[BodyParameter('texto', type: 'string|null', description: 'Obligatorio si no hay adjuntos.')]
    #[BodyParameter('adjuntos', type: 'list<string>', format: 'binary', description: 'Fotos o documentos (hasta 5).')]
    public function mensaje(Request $request, int $reclamo): JsonResponse
    {
        $r = $this->delCliente($request, $reclamo);
        $d = $request->validate([
            'texto' => ['required_without:adjuntos', 'nullable', 'string', 'max:2000'],
            'adjuntos' => ['nullable', 'array', 'max:5'],
            'adjuntos.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);
        $this->reclamos->mensaje($r, 'CLIENTE', $request->user(), $d['texto'] ?? null, $request->file('adjuntos', []));

        return response()->json(['data' => $this->json($r->fresh(), true)], 201);
    }

    /** Descargar un adjunto del reclamo. */
    public function adjunto(Request $request, int $reclamo, int $documento): StreamedResponse
    {
        $r = $this->delCliente($request, $reclamo);
        $doc = ReclamoDocumento::where('reclamo_id', $r->id)->whereNotNull('url')->findOrFail($documento);
        abort_unless(Storage::disk('local')->exists($doc->url), 404);

        return Storage::disk('local')->response($doc->url, $doc->nombre);
    }

    /** El reclamo como lo ve el cliente: las fechas en hora de Bolivia. */
    private function json(Reclamo $r, bool $detalle = false): array
    {
        $j = $this->reclamos->json($r, $detalle);
        $j['creado_en'] = EnviosCliente::local($j['creado_en']);
        if ($detalle) {
            $j['pagado_en'] = EnviosCliente::local($j['pagado_en']);
            $j['timeline'] = collect($j['timeline'])->map(fn ($t) => ['fecha' => EnviosCliente::local($t['fecha'])] + $t)->values();
        }

        return $j;
    }

    private function delCliente(Request $request, int $id): Reclamo
    {
        return Reclamo::where('cliente_id', $this->cliente($request)->id)->findOrFail($id);
    }
}
