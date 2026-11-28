<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\AjusteGuia;
use App\Support\Log\RePeso;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageLOG · LOG-07 Re-peso y ajuste (F2).
 *
 * Leer la pieza → lo declarado y lo que se cobra; medir (balanza o a mano) → "Calcular" muestra la
 * diferencia de peso tarifable e importe ("+ Bs 15,00"); después "Registrar ajuste" (cargo al cliente
 * o nota de débito a ERPbo si ya estaba facturada) o "Sin ajuste" con motivo. Con foto de la pieza en
 * la balanza.
 */
#[Group('LOG-06/08 Almacén y consolidación', weight: 6)]
class RePesoController extends Controller
{
    public function __construct(private RePeso $repeso) {}

    /** Lectura de la pieza: lo declarado, el importe actual de la guía y sus ajustes anteriores. */
    public function leer(Request $request): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:40']]);

        return response()->json(['data' => $this->repeso->declarado($this->repeso->pieza($d['codigo']))]);
    }

    /** Diferencia de peso tarifable e importe con lo medido (no guarda nada). */
    public function calcular(Request $request): JsonResponse
    {
        $d = $request->validate($this->reglasMedidas());
        $r = $this->repeso->calcular($this->repeso->pieza($d['codigo']), $d);
        unset($r['calculo']);

        return response()->json(['data' => $r + ['texto' => ($r['diferencia'] >= 0 ? '+ ' : '− ').'Bs '.number_format(abs($r['diferencia']), 2, ',', '.')]]);
    }

    /**
     * "Registrar ajuste" (`decision` AJUSTAR) o "Sin ajuste" (SIN_AJUSTE, con `motivo`). Multipart si va
     * la `foto` de la pieza en la balanza.
     */
    public function ajustar(Request $request): JsonResponse
    {
        $d = $request->validate($this->reglasMedidas() + [
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            'decision' => ['required', Rule::in(['AJUSTAR', 'SIN_AJUSTE'])],
            'motivo' => ['required_if:decision,SIN_AJUSTE', 'nullable', 'string', 'max:300'],
            'foto' => ['nullable', 'image', 'max:6144'],
        ]);
        $p = $this->repeso->pieza($d['codigo']);
        $medidas = collect($d)->only(['peso_kg', 'largo_cm', 'ancho_cm', 'alto_cm'])->all();
        $a = $d['decision'] === 'AJUSTAR'
            ? $this->repeso->ajustar($p, $medidas, $request->file('foto'), $request->user(), $d['sucursal_id'])
            : $this->repeso->sinAjuste($p, $medidas, $d['motivo'], $request->file('foto'), $request->user());

        return response()->json(['data' => [
            'ajuste' => $this->ajusteJson($a),
            ...$this->repeso->declarado($p->fresh('guia')),
        ]], 201);
    }

    private function reglasMedidas(): array
    {
        return [
            'codigo' => ['required', 'string', 'max:40'], 'peso_kg' => ['required', 'numeric', 'min:0.01', 'max:5000'],
            'largo_cm' => ['nullable', 'numeric', 'min:0', 'max:1000'], 'ancho_cm' => ['nullable', 'numeric', 'min:0', 'max:1000'], 'alto_cm' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ];
    }

    private function ajusteJson(AjusteGuia $a): array
    {
        return [
            'id' => $a->id, 'tipo' => $a->tipo,
            /** REGISTRADO (cargo o total nuevo), FACTURADO (nota de débito a ERPbo) o ANULADO (sin ajuste). */
            'estado' => $a->estado,
            'antes' => $a->valor_anterior, 'despues' => $a->valor_nuevo, 'diferencia' => (float) $a->diferencia_importe,
            'nota_debito_id' => $a->factura_id,
        ];
    }
}
