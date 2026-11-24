<?php

namespace App\Support\Tarifas;

use Illuminate\Validation\Rule;

/** ADM-08 -- reglas de la cabecera de un tarifario (panel web y API de StageADMIN). */
class TarifarioReglas
{
    public const METODOS = ['MATRIZ', 'DISTANCIA'];

    /** @param  string  $prefijo  `form` desde Livewire, vacío desde la API */
    public static function reglas(string $prefijo = ''): array
    {
        $p = $prefijo === '' ? '' : "{$prefijo}.";

        return [
            "{$p}nombre" => ['required', 'string', 'max:80'],
            "{$p}servicio_id" => ['required', Rule::exists('servicio', 'id')],
            "{$p}tipo_cliente_id" => ['nullable', Rule::exists('tipo_cliente', 'id')],
            "{$p}metodo" => ['required', Rule::in(self::METODOS)],
            "{$p}vigente_desde" => ['required', 'date'],
            "{$p}vigente_hasta" => ['nullable', 'date', "after_or_equal:{$p}vigente_desde"],
            "{$p}activo" => ['boolean'],
        ];
    }

    public static function atributos(string $prefijo = ''): array
    {
        $p = $prefijo === '' ? '' : "{$prefijo}.";

        return [
            "{$p}nombre" => 'nombre', "{$p}servicio_id" => 'servicio', "{$p}tipo_cliente_id" => 'tipo de cliente',
            "{$p}metodo" => 'método', "{$p}vigente_desde" => 'vigente desde', "{$p}vigente_hasta" => 'vigente hasta',
        ];
    }
}
