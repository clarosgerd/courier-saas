<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Pieza;
use App\Support\Etiquetas\EtiquetasManuales;
use App\Support\Mensajero\EtiquetasZpl;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * StageLOG · LOG-22 Regularización de etiquetas: pegar el sticker definitivo a las piezas con el
 * número escrito a mano antes de consolidarlas.
 *
 * Bandeja con pieza, número escrito, foto, mensajero, motivo y hace cuánto (rojo si pasan 2 horas).
 * "Imprimir sticker" → pegarlo → escanearlo para confirmar: la pieza sale de la bandeja y ya se puede
 * consolidar (LOG-08) y manifestar (LOG-09), que hasta entonces la rechazan.
 */
#[Group('LOG-22 Regularización de etiquetas', weight: 22)]
class EtiquetasController extends Controller
{
    public function __construct(private EtiquetasManuales $manuales) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer']]);
        $lista = $this->manuales->pendientes([(int) $f['sucursal_id']]);

        return response()->json(['data' => $lista, 'meta' => ['pendientes' => $lista->count(), 'demoradas' => $lista->where('demorada', true)->count(),
            'mensaje' => $lista->isEmpty() ? null : $lista->count().' pieza'.($lista->count() === 1 ? '' : 's').' con número a mano pendiente'.($lista->count() === 1 ? '' : 's')]]);
    }

    public function foto(int $etiqueta)
    {
        return EtiquetasManuales::foto($this->manuales->obtener($etiqueta));
    }

    /** "Imprimir sticker": la etiqueta ZPL de la pieza. */
    public function sticker(int $etiqueta, EtiquetasZpl $zpl): Response
    {
        $p = Pieza::with('guia')->findOrFail($this->manuales->obtener($etiqueta)->pieza_id);

        return response($zpl->generar($p->guia, $p->id), 200, ['Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => "inline; filename=\"pieza-{$p->nro_pieza}-guia-{$p->guia->numero}.zpl\""]);
    }

    /** Confirmar: se escaneó el sticker pegado (el código de la pieza). */
    public function confirmar(Request $request, int $etiqueta): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:40']]);

        return response()->json(['data' => $this->manuales->regularizar($etiqueta, $d['codigo'], $request->user())]);
    }
}
