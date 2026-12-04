<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Support\Log\ModoSimplificado;
use App\Support\Mensajero\CargaVehiculo;
use App\Support\Mensajero\TareasMensajero;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-05 Recepción de correspondencia (minidespacho de reparto).
 *
 * `GET /mensajero/carga`: el minidespacho de la ruta de hoy (número, zona, paradas, piezas por tipo,
 * monto a cobrar, "12 de 15 piezas cargadas" y pendientes por parada). Cómo recibir: teórica
 * (`recibir-todo`), física (`lecturas`: OK, AJENA "No es de tu minidespacho", DUPLICADA "Ya leída"
 * o DESCONOCIDA) o aleatoria (`muestra`: se leen solo las elegidas; si falta una, pasa a física).
 * `POST /mensajero/carga/salir`: "Salir a ruta"; en física, las que faltan con motivo (NO_ENCONTRADA,
 * DANADA, MANANA). La oficina ve cómo se recibió en LOG-18.
 */
#[Group('MSG-05 Recepción de correspondencia', weight: 5)]
class CargaController extends Controller
{
    public function __construct(private CargaVehiculo $carga, private TareasMensajero $tareas) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->carga->estado($this->carga->minidespacho($this->ruta($request), $request->user()))]);
    }

    /** "Recibo N bultos": conteo al recibir el minidespacho (obligatorio antes de recibir sin leer en una sucursal simplificada). */
    public function conteo(Request $request, ModoSimplificado $simple): JsonResponse
    {
        $d = $request->validate(['contado' => ['required', 'integer', 'min:0', 'max:100000']]);
        $m = $this->carga->minidespacho($this->ruta($request), $request->user());

        return response()->json(['data' => $simple->contarMinidespacho($m, 'LLEGADA', (int) $d['contado'], $request->user()) + ['carga' => $this->estado($request)]]);
    }

    /** Teórica: "Recibir todo" (carga sin leer). */
    public function recibirTodo(Request $request): JsonResponse
    {
        $m = $this->carga->minidespacho($this->ruta($request), $request->user());
        $this->carga->recibirTodo($m, $request->user());

        return response()->json(['data' => $this->estado($request)]);
    }

    /** Aleatoria: elige al azar las piezas que hay que leer (por defecto el 20 %). */
    public function muestra(Request $request): JsonResponse
    {
        $d = $request->validate(['porcentaje' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $m = $this->carga->minidespacho($this->ruta($request), $request->user());
        $n = $this->carga->muestra($m, (int) ($d['porcentaje'] ?? CargaVehiculo::MUESTRA_PCT));
        $estado = $this->estado($request);

        return response()->json(['data' => ['mensaje' => "Lee {$n} de {$estado['esperadas']} elegidas al azar"] + $estado]);
    }

    /** Física (o la muestra de la aleatoria): una pieza leída. */
    public function leer(Request $request): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:40']]);
        $m = $this->carga->minidespacho($this->ruta($request), $request->user());
        $r = $this->carga->leer($m, $request->user(), $d['codigo']);

        return response()->json(['data' => $r + $this->estado($request)]);
    }

    /** "Salir a ruta": `faltantes` = [{pieza_id, motivo}] por cada pieza no leída en una recepción física. */
    public function salir(Request $request): JsonResponse
    {
        $d = $request->validate([
            'faltantes' => ['sometimes', 'array'], 'faltantes.*.pieza_id' => ['required', 'uuid'],
            'faltantes.*.motivo' => ['required', Rule::in(array_keys(CargaVehiculo::MOTIVOS))],
        ]);
        $ruta = $this->ruta($request);
        $this->carga->salir($ruta, $this->carga->minidespacho($ruta, $request->user()), $request->user(), collect($d['faltantes'] ?? [])->pluck('motivo', 'pieza_id')->all());

        return response()->json(['data' => $this->estado($request)]);
    }

    private function estado(Request $request): array
    {
        return $this->carga->estado($this->carga->minidespacho($this->ruta($request), $request->user()));
    }

    private function ruta(Request $request)
    {
        return $this->tareas->rutaDeHoy($request->user())
            ?? throw ValidationException::withMessages(['ruta' => 'Hoy no tenés una ruta publicada para cargar.']);
    }
}
