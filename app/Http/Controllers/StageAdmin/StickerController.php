<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Etiquetas\Stickers;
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
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * StageADMIN · ADM-27 Stickers prenumerados: del pedido a la imprenta hasta su uso.
 *
 * Pedidos de fabricación (Borrador → En imprenta → Recibido, o Anulado) con formato, cantidad,
 * stickers por rollo, imprenta y costo; el sistema propone el rango siguiente. Archivo para la
 * imprenta (todos los códigos con su rollo), vista previa del sticker y, al recibir, los rollos
 * (L0001-R001 …) con sus etiquetas de núcleo. Rollos: asignar a un mensajero o sucursal, devolver,
 * marcar perdido. Consumo por lote con la alerta de pocos rollos en almacén.
 */
#[Group('ADM-27 Stickers prenumerados', weight: 27)]
class StickerController extends Controller
{
    public function __construct(private Stickers $stickers) {}

    #[QueryParameter('estado', type: 'string', description: 'BORRADOR, EN_IMPRENTA, RECIBIDO o ANULADO.')]
    public function lotes(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['nullable', Rule::in(['BORRADOR', 'EN_IMPRENTA', 'RECIBIDO', 'ANULADO'])]]);

        return response()->json(['data' => DB::table('lote_etiquetas')->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))->orderByDesc('numero')->get()
            ->map(fn ($l) => $this->stickers->loteJson($l))->values()]);
    }

    /** El rango que tendría un pedido nuevo ("del 251 al 750"). */
    #[QueryParameter('cantidad', type: 'int', required: true)]
    public function propuesta(Request $request): JsonResponse
    {
        $d = $request->validate(['cantidad' => ['required', 'integer', 'min:1', 'max:1000000']]);

        return response()->json(['data' => $this->stickers->propuesta((int) $d['cantidad'])]);
    }

    /** "Nuevo pedido": formato, cantidad, stickers por rollo, imprenta y costo. */
    public function crearLote(Request $request): JsonResponse
    {
        $d = $request->validate(['formato' => ['required', Rule::in(Stickers::FORMATOS)], 'cantidad' => ['required', 'integer', 'min:1', 'max:1000000'],
            'por_rollo' => ['required', 'integer', 'min:1', 'max:100000'], 'proveedor' => ['nullable', 'string', 'max:120'],
            'costo_total' => ['nullable', 'numeric', 'min:0'], 'observaciones' => ['nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->stickers->loteJson($this->stickers->crearLote($d, $request->user()))], 201);
    }

    public function lote(int $lote): JsonResponse
    {
        $l = $this->stickers->lote($lote);

        return response()->json(['data' => [...$this->stickers->loteJson($l),
            'rollos_detalle' => DB::table('rollo_etiquetas')->where('lote_id', $l->id)->orderBy('codigo')->get()->map(fn ($r) => $this->stickers->rolloJson($r))->values()]]);
    }

    /** "Descargar archivo para la imprenta": todos los códigos con su rollo (Excel). */
    public function archivo(int $lote): BinaryFileResponse
    {
        $l = $this->stickers->lote($lote);
        $ruta = Storage::disk('local')->path('exportes/'.Str::uuid().'.xlsx');
        @mkdir(dirname($ruta), 0775, true);
        $w = new Writer;
        $w->openToFile($ruta);
        $w->addRow(Row::fromValuesWithStyle(['Rollo', 'Serie', 'Código'], new Style(fontBold: true)));
        foreach ($this->stickers->archivo($l) as $f) {
            $w->addRow(Row::fromValues([$f['rollo'], $f['serie'], $f['codigo']]));
        }
        $w->close();

        return response()->download($ruta, 'stickers-lote-'.$l->numero.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /** Vista previa del sticker (los tres primeros códigos del lote). */
    public function vistaPrevia(int $lote): Response
    {
        $l = $this->stickers->lote($lote);
        $items = collect(range((int) $l->serie_desde, min((int) $l->serie_desde + 2, (int) $l->serie_hasta)))
            ->map(fn ($s) => ['codigo' => Stickers::codigo($s), 'nota' => 'Pegue y escanee', 'qr' => $this->qr(Stickers::codigo($s))]);

        return $this->pdf('Sticker '.$l->formato, $items, ['10X5' => 90, '10X10' => 150, '10X15' => 210][$l->formato]);
    }

    /** Etiquetas de núcleo de los rollos de un lote recibido. */
    public function nucleos(int $lote): Response
    {
        $l = $this->stickers->lote($lote);
        $items = DB::table('rollo_etiquetas')->where('lote_id', $l->id)->orderBy('codigo')->get()
            ->map(fn ($r) => ['codigo' => $r->codigo, 'nota' => Stickers::codigo((int) $r->serie_desde).' a '.Stickers::codigo((int) $r->serie_hasta), 'qr' => $this->qr($r->codigo)]);
        abort_if($items->isEmpty(), 404);

        return $this->pdf('Núcleos lote '.$l->numero, $items, 90);
    }

    public function enviar(int $lote): JsonResponse
    {
        return response()->json(['data' => $this->stickers->loteJson($this->stickers->enviar($lote))]);
    }

    /** "Recibir lote": crea sus rollos en almacén. */
    public function recibir(int $lote): JsonResponse
    {
        return response()->json(['data' => $this->stickers->loteJson($this->stickers->recibir($lote))]);
    }

    public function anular(Request $request, int $lote): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:300']]);

        return response()->json(['data' => $this->stickers->loteJson($this->stickers->anularLote($lote, $d['motivo']))]);
    }

    #[QueryParameter('estado', type: 'string', description: 'EN_ALMACEN, ASIGNADO, AGOTADO, PERDIDO o ANULADO.')]
    #[QueryParameter('lote_id', type: 'int')]
    #[QueryParameter('user_id', type: 'int', description: 'Mensajero.')]
    public function rollos(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['nullable', Rule::in(['EN_ALMACEN', 'ASIGNADO', 'AGOTADO', 'PERDIDO', 'ANULADO'])], 'lote_id' => ['nullable', 'integer'], 'user_id' => ['nullable', 'integer']]);

        return response()->json(['data' => DB::table('rollo_etiquetas')->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->when($f['lote_id'] ?? null, fn ($q, $l) => $q->where('lote_id', $l))->when($f['user_id'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
            ->orderBy('codigo')->limit(500)->get()->map(fn ($r) => $this->stickers->rolloJson($r))->values()]);
    }

    /** Asignar a un mensajero (`user_id`) o a una sucursal (`sucursal_id`, para el mostrador). */
    public function asignar(Request $request, int $rollo): JsonResponse
    {
        $d = $request->validate(['user_id' => ['nullable', 'required_without:sucursal_id', 'integer', 'exists:users,id'], 'sucursal_id' => ['nullable', 'integer', 'exists:branches,id']]);

        return response()->json(['data' => $this->stickers->rolloJson($this->stickers->asignar($rollo, $d['user_id'] ?? null, $d['sucursal_id'] ?? null, $request->user()))]);
    }

    public function devolver(int $rollo): JsonResponse
    {
        return response()->json(['data' => $this->stickers->rolloJson($this->stickers->devolver($rollo))]);
    }

    /** Marcar perdido: los stickers que no se usaron quedan anulados. */
    public function perdido(Request $request, int $rollo): JsonResponse
    {
        $d = $request->validate(['observacion' => ['nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->stickers->rolloJson($this->stickers->perdido($rollo, $d['observacion'] ?? null))]);
    }

    /** Consumo por lote (usados y disponibles) y la alerta de pocos rollos en almacén. */
    public function consumo(): JsonResponse
    {
        return response()->json(['data' => $this->stickers->consumo()]);
    }

    private function qr(string $valor): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode((string) QrCode::size(110)->generate($valor));
    }

    private function pdf(string $titulo, $items, int $alto): Response
    {
        $pdf = Pdf::loadView('pdf.stickers', ['titulo' => $titulo, 'items' => $items, 'alto' => $alto, 'empresa' => tenant('name') ?? config('app.name')])->setPaper('letter');

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.Str::slug($titulo).'.pdf"']);
    }
}
