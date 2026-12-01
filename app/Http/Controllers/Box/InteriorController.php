<?php

namespace App\Http\Controllers\Box;

use App\Http\Controllers\Controller;
use App\Support\Box\InteriorBox;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageBOX · BOX-05 Envíos al interior.
 *
 * Convenios: las courriers de la plataforma con las que hay convenio de entrega (ciudades que
 * atienden, servicio y crédito); "Nuevo convenio" se lo pide a la courier, que lo aprueba en su
 * StageLOG (LOG-23). Nueva solicitud: uno o varios paquetes del mismo cliente (ya en Bolivia), la
 * courier con convenio para esa ciudad, destinatario (precargado con el cliente), dirección y quién
 * paga el tramo. Seguimiento: estado de la solicitud (Solicitado, Aceptado, Rechazado con motivo),
 * guía de la courier y su último estado; el detalle trae el rastreo unificado de las dos empresas.
 */
#[Group('BOX-05 Envíos al interior', weight: 5)]
class InteriorController extends Controller
{
    public function __construct(private InteriorBox $interior) {}

    public function convenios(): JsonResponse
    {
        return response()->json(['data' => $this->interior->convenios()]);
    }

    /** "Nuevo convenio": pedírselo a una courier de la plataforma (por su identificador). */
    public function solicitarConvenio(Request $request): JsonResponse
    {
        $d = $request->validate(['empresa' => ['required', 'string', 'max:100']]);

        return response()->json(['data' => $this->interior->solicitarConvenio($d['empresa'])], 201);
    }

    #[QueryParameter('estado', type: 'string', description: 'SOLICITADO, ACEPTADO o RECHAZADO.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['nullable', Rule::in(['SOLICITADO', 'ACEPTADO', 'RECHAZADO'])]]);

        return response()->json(['data' => $this->interior->envios($f['estado'] ?? null)]);
    }

    /** Nueva solicitud de envío al interior. */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'paquete_ids' => ['required', 'array', 'min:1', 'max:50'], 'paquete_ids.*' => ['integer'],
            /** La courier con convenio (su id en la plataforma). */
            'empresa_id' => ['required', 'string', 'max:100'],
            /** Código de la ciudad de destino (LPB, CBB…). */
            'ciudad_destino' => ['required', 'string', 'size:3'],
            /** Sin destinatario: el cliente del casillero. */
            'destinatario' => ['nullable', 'array'], 'destinatario.nombre' => ['nullable', 'string', 'max:150'],
            'destinatario.celular' => ['nullable', 'string', 'max:20'], 'destinatario.documento' => ['nullable', 'string', 'max:20'],
            'direccion' => ['required', 'string', 'max:255'], 'referencia' => ['nullable', 'string', 'max:255'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'], 'lng' => ['nullable', 'numeric', 'between:-180,180'],
            /** INCLUIDO: lo paga la empresa (a crédito con la courier); CLIENTE: la courier lo cobra al entregar. */
            'quien_paga' => ['nullable', Rule::in(['INCLUIDO', 'CLIENTE'])],
        ]);

        return response()->json(['data' => $this->interior->solicitarEnvio($d, $request->user())], 201);
    }

    /** Con el rastreo unificado (eventos públicos del casillero y de la courier). */
    public function show(int $envio): JsonResponse
    {
        return response()->json(['data' => $this->interior->detalle($envio)]);
    }
}
