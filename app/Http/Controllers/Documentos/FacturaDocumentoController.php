<?php

namespace App\Http\Controllers\Documentos;

use App\Http\Controllers\Controller;
use App\Models\Factura;
use App\Support\Facturacion\RepresentacionGrafica;
use Dedoc\Scramble\Attributes\ExcludeRouteFromDocs;
use Illuminate\Http\Response;

/**
 * El PDF y el XML de una factura emitida, por un enlace firmado (`Factura::urlDocumento`) que vence
 * a los 7 días: así lo abren StageADMIN, StageCLI y StageWEB en otra pestaña, sin token.
 */
class FacturaDocumentoController extends Controller
{
    #[ExcludeRouteFromDocs]
    public function __invoke(int $factura, string $formato, RepresentacionGrafica $grafica): Response
    {
        $f = Factura::findOrFail($factura);
        abort_unless($grafica->disponible($f), 404, 'La factura todavía no fue emitida.');

        if ($formato === 'xml') {
            abort_unless(filled($f->erp_xml), 404, 'La factura no tiene XML (no se emitió con ERPbo).');

            return response($f->erp_xml, 200, [
                'Content-Type' => 'application/xml; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="factura-'.$f->erp_numero.'.xml"',
            ]);
        }

        return $grafica->pdf($f);
    }
}
