<?php

namespace App\Http\Controllers\StageCli;

use App\Support\Cli\EnviosCliente;
use App\Support\Pagos\Cupones;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * StageCLI · CLI-15 "Mis cupones" y CLI-08 el cupón como forma de pago.
 *
 * Tarjetas con código, tipo, saldo o envíos restantes, vigencia y el historial de uso (guía y monto).
 * "Validar" dice lo que cubre un cupón sobre un importe y el saldo que le queda, sin usarlo: el
 * cupón se usa al confirmar el envío (`pago.cupon` en `POST /cli/envios`).
 */
#[Group('CLI-15 Pagos, facturas y estado de cuenta', weight: 15)]
class CuponController extends CliController
{
    public function __construct(private Cupones $cupones) {}

    /** Mis cupones: los asignados a mí (o a mi NIT) y los que ya usé. */
    public function index(Request $request): JsonResponse
    {
        $cliente = $this->cliente($request);

        return response()->json(['data' => $this->cupones->deCliente($cliente)->map(function ($c) use ($cliente) {
            $j = $this->cupones->json($c, true, $cliente->id);

            return collect($j)->except(['precio_venta', 'factura_id', 'motivo_anulacion', 'modo_facturacion'])
                ->put('usos_detalle', collect($j['usos_detalle'])->reject(fn ($u) => $u['anulado'])->map(fn ($u) => collect($u)->only(['fecha', 'guia', 'monto'])->put('fecha', EnviosCliente::local($u['fecha'])))->values())
                ->all();
        })->values()]);
    }

    /** Lo que cubre un cupón sobre el importe del envío (sin usarlo). */
    public function validar(Request $request): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:20'], 'importe' => ['required', 'numeric', 'gt:0'],
            'servicio_id' => ['nullable', 'integer'], 'peso_kg' => ['nullable', 'numeric', 'gt:0']]);

        return response()->json(['data' => $this->cupones->previsualizar($d['codigo'], (float) $d['importe'], $this->cliente($request)->id,
            $d['servicio_id'] ?? null, isset($d['peso_kg']) ? (float) $d['peso_kg'] : null)]);
    }
}
