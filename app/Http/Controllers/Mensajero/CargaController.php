<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Support\Mensajero\CargaVehiculo;
use App\Support\Mensajero\TareasMensajero;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-05 Carga del vehículo.
 *
 * `GET /mensajero/carga`: acta de carga de la ruta de hoy (se abre sola) con "12 de 15 piezas
 * cargadas" y pendientes por parada. `POST /mensajero/carga/lecturas`: cada pieza (escáner continuo):
 * OK, AJENA ("No es de tu ruta"), DUPLICADA ("Ya leída") o DESCONOCIDA. `POST /mensajero/carga/salir`:
 * "Salir a ruta"; las que faltan, con motivo (NO_ENCONTRADA, DANADA, MANANA). El operador confirma el
 * acta en StageLOG (`POST /log/actas/{acta}/confirmar`).
 */
#[Group('MSG-05 Carga del vehículo', weight: 5)]
class CargaController extends Controller
{
    public function __construct(private CargaVehiculo $carga, private TareasMensajero $tareas) {}

    public function show(Request $request): JsonResponse
    {
        $ruta = $this->ruta($request);

        return response()->json(['data' => $this->carga->estado($ruta, $this->carga->acta($ruta, $request->user()))]);
    }

    public function leer(Request $request): JsonResponse
    {
        $d = $request->validate(['codigo' => ['required', 'string', 'max:40']]);
        $ruta = $this->ruta($request);
        $acta = $this->carga->acta($ruta, $request->user());
        $r = $this->carga->leer($ruta, $acta, $request->user(), $d['codigo']);

        return response()->json(['data' => $r + $this->carga->estado($ruta, $this->carga->acta($ruta, $request->user()))]);
    }

    /** "Salir a ruta": `faltantes` = [{pieza_id, motivo}] por cada pieza no cargada. */
    public function salir(Request $request): JsonResponse
    {
        $d = $request->validate([
            'faltantes' => ['sometimes', 'array'], 'faltantes.*.pieza_id' => ['required', 'uuid'],
            'faltantes.*.motivo' => ['required', Rule::in(array_keys(CargaVehiculo::MOTIVOS))],
        ]);
        $ruta = $this->ruta($request);
        $acta = $this->carga->acta($ruta, $request->user());
        $this->carga->salir($ruta, $acta, $request->user(), collect($d['faltantes'] ?? [])->pluck('motivo', 'pieza_id')->all());

        return response()->json(['data' => $this->carga->estado($ruta, $this->carga->acta($ruta, $request->user()))]);
    }

    private function ruta(Request $request)
    {
        return $this->tareas->rutaDeHoy($request->user())
            ?? throw ValidationException::withMessages(['ruta' => 'Hoy no tenés una ruta publicada para cargar.']);
    }
}
