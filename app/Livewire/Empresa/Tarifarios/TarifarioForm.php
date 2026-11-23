<?php

namespace App\Livewire\Empresa\Tarifarios;

use Illuminate\Validation\Rule;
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

    /** Valida `form.*` en el componente y devuelve los datos listos para el modelo. */
    public static function validar(Component $componente, array $form, bool $metodoBloqueado = false): array
    {
        $datos = $componente->validate([
            'form.nombre' => ['required', 'string', 'max:80'],
            'form.servicio_id' => ['required', Rule::exists('servicio', 'id')],
            'form.tipo_cliente_id' => ['nullable', Rule::exists('tipo_cliente', 'id')],
            'form.metodo' => ['required', Rule::in(['MATRIZ', 'DISTANCIA'])],
            'form.vigente_desde' => ['required', 'date'],
            'form.vigente_hasta' => ['nullable', 'date', 'after_or_equal:form.vigente_desde'],
            'form.activo' => ['boolean'],
        ], [], [
            'form.nombre' => 'nombre', 'form.servicio_id' => 'servicio', 'form.tipo_cliente_id' => 'tipo de cliente',
            'form.metodo' => 'método', 'form.vigente_desde' => 'vigente desde', 'form.vigente_hasta' => 'vigente hasta',
        ])['form'];

        $datos['tipo_cliente_id'] = $datos['tipo_cliente_id'] ?: null;
        $datos['vigente_hasta'] = $datos['vigente_hasta'] ?: null;
        if ($metodoBloqueado) {
            // Con precios ya cargados, cambiar MATRIZ <-> DISTANCIA dejaría filas huérfanas del otro método.
            unset($datos['metodo']);
        }

        return $datos;
    }
}
