<?php

namespace App\Support\Tarifas;

use Illuminate\Validation\Rule;

/**
 * ADM-07 -- reglas y defaults de un servicio (API
 * de StageADMIN). Defaults = los de la tabla `servicio` (migración de fase 3).
 */
class ServicioReglas
{
    public const AMBITOS = ['LOCAL', 'NACIONAL', 'AEREO'];

    public static function defaults(): array
    {
        return [
            'codigo' => '', 'nombre' => '', 'ambito' => 'NACIONAL', 'tipo_carga' => null, 'horas_compromiso' => null,
            'factor_volumetrico' => 5000, 'admite_seguro' => true, 'exige_foto_recojo' => false,
            'exige_doc_entrega' => false, 'permite_ventana_entrega' => true, 'permite_cambio_fecha' => true,
            'permite_cambio_lugar' => true, 'cambio_lugar_requiere_aprobacion' => false, 'permite_autorizado' => true,
            'max_dias_reprogramar' => 5, 'visible_cliente' => true, 'activo' => true, 'peso_max_pieza_kg' => null,
            'requiere_habilitacion' => false, 'habilitacion' => 'MANUAL',
        ];
    }

    /** @param  ?int  $ignorarId  servicio en edición (para el `unique` del código) */
    public static function reglas(?int $ignorarId = null): array
    {
        return [
            'codigo' => ['required', 'string', 'max:10', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('servicio', 'codigo')->ignore($ignorarId)],
            'nombre' => ['required', 'string', 'max:80'],
            'ambito' => ['required', Rule::in(self::AMBITOS)],
            'tipo_carga' => ['nullable', Rule::exists('tipo_carga', 'codigo')],
            'horas_compromiso' => ['nullable', 'integer', 'min:1', 'max:720'],
            'factor_volumetrico' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'admite_seguro' => ['boolean'],
            'exige_foto_recojo' => ['boolean'],
            'exige_doc_entrega' => ['boolean'],
            'permite_ventana_entrega' => ['boolean'],
            'permite_cambio_fecha' => ['boolean'],
            'permite_cambio_lugar' => ['boolean'],
            'cambio_lugar_requiere_aprobacion' => ['boolean'],
            'permite_autorizado' => ['boolean'],
            'max_dias_reprogramar' => ['required', 'integer', 'min:0', 'max:60'],
            'visible_cliente' => ['boolean'],
            // Tope por pieza ("Más de 70 kg: elige el servicio Carga"); vacío = sin tope.
            'peso_max_pieza_kg' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            // StageCLI "Alta de servicio": el cliente lo pide; AUTOMATICA se habilita sola, MANUAL la revisa la empresa.
            'requiere_habilitacion' => ['boolean'],
            'habilitacion' => [Rule::in(['AUTOMATICA', 'MANUAL'])],
            'activo' => ['boolean'],
        ];
    }

    public static function atributos(): array
    {
        return [
            'codigo' => 'código', 'nombre' => 'nombre', 'ambito' => 'ámbito', 'tipo_carga' => 'tipo de carga',
            'horas_compromiso' => 'horas comprometidas', 'factor_volumetrico' => 'factor volumétrico',
            'max_dias_reprogramar' => 'máximo de días para reprogramar', 'peso_max_pieza_kg' => 'peso máximo por pieza',
        ];
    }

    /** Antepone un prefijo a las claves (`form.codigo`) -- para validar desde Livewire. */
    public static function conPrefijo(array $reglas, string $prefijo): array
    {
        return collect($reglas)->mapWithKeys(fn ($v, $k) => ["{$prefijo}.{$k}" => $v])->all();
    }
}
