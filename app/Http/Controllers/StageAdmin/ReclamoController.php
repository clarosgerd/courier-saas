<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Reclamo;
use App\Models\ReclamoDocumento;
use App\Support\Reclamos\Reclamos;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * StageADMIN · bandeja de reclamos de clientes (presentados desde StageCLI o abiertos desde una
 * excepción): ponerlos en revisión, aprobarlos con el monto (hasta el asegurado), rechazarlos con
 * la resolución, marcarlos pagados y escribirle al cliente. Cada cambio le llega por WhatsApp.
 */
#[Group('ADM-10 Clientes', weight: 10)]
class ReclamoController extends Controller
{
    public function __construct(private Reclamos $reclamos) {}

    #[QueryParameter('estado', type: "'RECIBIDO'|'EN_REVISION'|'APROBADO'|'RECHAZADO'|'PAGADO'|'abiertos'", description: 'Default "abiertos" (recibidos y en revisión).')]
    #[QueryParameter('cliente_id', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['sometimes', Rule::in([...array_keys(Reclamos::ESTADOS), 'abiertos'])], 'cliente_id' => ['sometimes', 'integer']]);
        $estado = $f['estado'] ?? 'abiertos';
        $lista = Reclamo::with('cliente:id,codigo,nombre')
            ->when($estado === 'abiertos', fn ($q) => $q->whereIn('estado', ['RECIBIDO', 'EN_REVISION']), fn ($q) => $q->where('estado', $estado))
            ->when($f['cliente_id'] ?? null, fn ($q, $id) => $q->where('cliente_id', $id))
            ->orderBy('plazo_respuesta')->orderBy('numero')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn (Reclamo $r) => [
            ...$this->reclamos->json($r),
            'cliente' => $r->cliente ? ['id' => $r->cliente->id, 'codigo' => $r->cliente->codigo, 'nombre' => $r->cliente->nombre] : null,
        ])->values()]);
    }

    public function show(Reclamo $reclamo): JsonResponse
    {
        return response()->json(['data' => $this->reclamos->json($reclamo, true)]);
    }

    public function revisar(Request $request, Reclamo $reclamo): JsonResponse
    {
        return response()->json(['data' => $this->reclamos->json($this->reclamos->cambiarEstado($reclamo, 'EN_REVISION', $request->user()), true)]);
    }

    #[BodyParameter('monto_aprobado', type: 'float', description: 'Hasta el monto asegurado si la guía iba asegurada.', required: true)]
    #[BodyParameter('resolucion', type: 'string|null')]
    public function aprobar(Request $request, Reclamo $reclamo): JsonResponse
    {
        $d = $request->validate(['monto_aprobado' => ['required', 'numeric', 'min:0', 'max:99999999'], 'resolucion' => ['nullable', 'string', 'max:2000']]);

        return response()->json(['data' => $this->reclamos->json($this->reclamos->cambiarEstado($reclamo, 'APROBADO', $request->user(), $d), true)]);
    }

    #[BodyParameter('resolucion', type: 'string', required: true)]
    public function rechazar(Request $request, Reclamo $reclamo): JsonResponse
    {
        $d = $request->validate(['resolucion' => ['required', 'string', 'max:2000']]);

        return response()->json(['data' => $this->reclamos->json($this->reclamos->cambiarEstado($reclamo, 'RECHAZADO', $request->user(), $d), true)]);
    }

    #[BodyParameter('referencia', type: 'string|null', description: 'Comprobante de la transferencia.')]
    #[BodyParameter('a_cuenta_corriente', type: 'bool', description: 'Cliente con crédito: abonar el monto aprobado a su cuenta corriente en vez de transferir.')]
    public function pagar(Request $request, Reclamo $reclamo): JsonResponse
    {
        $d = $request->validate(['referencia' => ['nullable', 'string', 'max:100'], 'a_cuenta_corriente' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $this->reclamos->json($this->reclamos->cambiarEstado($reclamo, 'PAGADO', $request->user(), $d), true)]);
    }

    #[BodyParameter('texto', type: 'string|null')]
    #[BodyParameter('adjuntos', type: 'list<string>', format: 'binary')]
    public function mensaje(Request $request, Reclamo $reclamo): JsonResponse
    {
        $d = $request->validate([
            'texto' => ['required_without:adjuntos', 'nullable', 'string', 'max:2000'],
            'adjuntos' => ['nullable', 'array', 'max:5'], 'adjuntos.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);
        $this->reclamos->mensaje($reclamo, 'EMPRESA', $request->user(), $d['texto'] ?? null, $request->file('adjuntos', []));

        return response()->json(['data' => $this->reclamos->json($reclamo->fresh(), true)], 201);
    }

    public function adjunto(Reclamo $reclamo, int $documento): StreamedResponse
    {
        $doc = ReclamoDocumento::where('reclamo_id', $reclamo->id)->whereNotNull('url')->findOrFail($documento);
        abort_unless(Storage::disk('local')->exists($doc->url), 404);

        return Storage::disk('local')->response($doc->url, $doc->nombre);
    }
}
