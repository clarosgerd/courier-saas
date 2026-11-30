<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Transportista;
use App\Support\Air\Interlinea;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * StageLOG · LOG-11 Interlínea con una aerolínea de la plataforma (lado del courier).
 *
 * Se vincula un transportista con la aerolínea (su identificador en STAGE-CARGO) y se le pide el
 * convenio; la aerolínea lo aprueba en su StageAIR. Con el convenio aprobado, la salida de un
 * despacho por ese transportista emite sola la AWB en la aerolínea (queda en el despacho como
 * `interlinea_awb`) y el despegue del vuelo registra el evento VUE en las guías de las sacas. Sin
 * convenio aprobado, la salida se rechaza.
 */
#[Group('LOG-11 Red de hubs y tramos', weight: 11)]
class InterlineaController extends Controller
{
    public function __construct(private Interlinea $interlinea) {}

    /** Estado del convenio con la aerolínea vinculada (`data` null si el transportista no es interlínea). */
    public function show(Transportista $transportista): JsonResponse
    {
        return response()->json(['data' => $this->interlinea->estado($transportista)]);
    }

    /** Vincular el transportista con la aerolínea y pedirle el convenio. */
    public function solicitar(Request $request, Transportista $transportista): JsonResponse
    {
        $d = $request->validate([
            /** Identificador de la aerolínea en la plataforma (su subdominio). */
            'aerolinea' => ['required', 'string', 'max:100'],
        ]);

        return response()->json(['data' => $this->interlinea->solicitar($transportista, $d['aerolinea'])]);
    }
}
