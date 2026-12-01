<?php

namespace App\Http\Controllers\Box;

use App\Http\Controllers\Controller;
use App\Models\BoxPaquete;
use App\Support\Box\RecepcionBox;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * StageBOX · Paquetes sin identificar.
 *
 * Los que llegaron al warehouse sin prealerta ni código de casillero: tracking, foto, nombre de la
 * etiqueta, peso y días en el warehouse (en rojo desde `box.dias_urgente_sin_identificar`, 7). Se
 * buscan los clientes posibles por el nombre de la etiqueta y se les avisa por WhatsApp; se asignan
 * a un casillero (con la prealerta, si el cliente la cargó después: nace su guía y le llega el
 * aviso) o se devuelven a la tienda con motivo.
 */
#[Group('BOX-02 Sin identificar', weight: 2)]
class SinIdentificarController extends Controller
{
    public function __construct(private RecepcionBox $recepcion) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true, description: 'El warehouse.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer']]);
        $this->exigirPermisoEnSucursal($request, 'box.identificar', (int) $f['sucursal_id']);

        return response()->json(['data' => $this->recepcion->sinIdentificar((int) $f['sucursal_id'])]);
    }

    public function asignar(Request $request, BoxPaquete $paquete): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'box.identificar', $paquete->sucursal_id);
        $d = $request->validate(['casillero' => ['required', 'string', 'max:12'], 'prealerta_id' => ['nullable', 'integer']]);

        return response()->json(['data' => RecepcionBox::json($this->recepcion->asignar($paquete, $d['casillero'], $d['prealerta_id'] ?? null, $request->user()))]);
    }

    /** "Devolver a la tienda". */
    public function devolver(Request $request, BoxPaquete $paquete): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'box.identificar', $paquete->sucursal_id);
        $d = $request->validate(['motivo' => ['required', 'string', 'max:300']]);

        return response()->json(['data' => RecepcionBox::json($this->recepcion->devolver($paquete, $d['motivo']))]);
    }

    /** Clientes con un nombre parecido al de la etiqueta. */
    public function posibles(Request $request, BoxPaquete $paquete): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'box.identificar', $paquete->sucursal_id);

        return response()->json(['data' => $this->recepcion->posibles($paquete)]);
    }

    /** "Avisar a clientes posibles" (WhatsApp `box_paquete_sin_identificar`: nombre, tracking, código). */
    public function avisar(Request $request, BoxPaquete $paquete): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'box.identificar', $paquete->sucursal_id);
        $d = $request->validate(['casilleros' => ['required', 'array', 'min:1', 'max:20'], 'casilleros.*' => ['string', 'max:12']]);

        return response()->json(['data' => ['avisados' => $this->recepcion->avisarPosibles($paquete, $d['casilleros'])]]);
    }
}
