<?php

namespace App\Livewire\Empresa\Tarifarios;

use App\Support\Tarifas\TarifarioReglas;
use Livewire\Component;

/** Cabecera de un tarifario (nombre, servicio, método, vigencia) -- compartida por el alta y el editor. */
class TarifarioForm
{
    public static function valoresPorDefecto(): array
    {
        return [
            'nombre' => '', 'servicio_id' => '', 'tipo_cliente_id' => '', 'metodo' => 'MATRIZ',
            'vigente_desde' => now()->toDateString(), 'vigente_hasta' => '', 'activo' => true,
        ];
    }

    /** Valida `form.*` en el componente (reglas de `TarifarioReglas`, las mismas de la API) y devuelve los datos listos para el modelo. */
    public static function validar(Component $componente, array $form, bool $metodoBloqueado = false): array
    {
        $datos = $componente->validate(TarifarioReglas::reglas('form'), [], TarifarioReglas::atributos('form'))['form'];

        $datos['tipo_cliente_id'] = $datos['tipo_cliente_id'] ?: null;
        $datos['vigente_hasta'] = $datos['vigente_hasta'] ?: null;
        if ($metodoBloqueado) {
            // Con precios ya cargados, cambiar MATRIZ <-> DISTANCIA dejaría filas huérfanas del otro método.
            unset($datos['metodo']);
        }

        return $datos;
    }
}
