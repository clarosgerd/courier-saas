<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * StageBACK -- catálogos/plantillas realmente centralizados (4.6): el
 * maestro de cada uno vive en central_db (migración central homónima a la
 * de cada tenant) y se empuja a cada empresa con
 * `SincronizarCatalogoCentralAction` (push on-demand, decisión del
 * usuario) -- nunca es lectura en vivo, cada tenant sigue con su copia
 * física propia.
 *
 * `estado_tracking_tenant` queda afuera a propósito: es el override *por
 * empresa* de la fase 2, exactamente lo opuesto de "centralizado".
 *
 * `pk` es la clave con la que se direcciona una fila desde el CRUD central
 * (`codigo` o `id`, según la tabla). `unique_by` es la clave *natural* que
 * identifica la misma fila entre central y cada tenant durante la
 * sincronización -- nunca el `id` autoincremental: cada tenant puede
 * asignarle un id físico distinto a la misma fila sin que importe, nada
 * del dominio referencia el id de *otro* lado, solo el propio.
 */
class CatalogoCentralRegistry
{
    public const TIPOS = [
        'pais' => [
            'pk' => 'codigo',
            'unique_by' => ['codigo'],
            'columnas' => ['codigo', 'nombre', 'prefijo_tel'],
        ],
        'ciudad' => [
            'pk' => 'id',
            'unique_by' => ['codigo'],
            'columnas' => ['codigo', 'nombre', 'departamento', 'pais_codigo', 'zona_horaria', 'activo'],
        ],
        'tipo_documento' => [
            'pk' => 'codigo',
            'unique_by' => ['codigo'],
            'columnas' => ['codigo', 'descripcion'],
        ],
        'estado_tracking' => [
            'pk' => 'codigo',
            'unique_by' => ['codigo'],
            'columnas' => ['codigo', 'nombre_interno', 'nombre_publico', 'visible_publico', 'orden', 'es_final'],
        ],
        'motivo_no_entrega' => [
            'pk' => 'id',
            'unique_by' => ['codigo'],
            'columnas' => ['codigo', 'descripcion', 'reprogramable'],
        ],
        'tipo_carga' => [
            'pk' => 'codigo',
            'unique_by' => ['codigo'],
            'columnas' => ['codigo', 'descripcion', 'restringida', 'prohibida_aerea'],
        ],
        'tipo_embalaje' => [
            'pk' => 'codigo',
            'unique_by' => ['codigo'],
            'columnas' => ['codigo', 'descripcion', 'requiere_dimensiones', 'peso_maximo_kg'],
        ],
        'plantilla_notificacion' => [
            'pk' => 'id',
            'unique_by' => ['evento', 'canal'],
            'columnas' => ['evento', 'canal', 'plantilla_ext', 'cuerpo', 'activa'],
        ],
    ];

    /**
     * Reusado por `CatalogoCentralController` (API) y `Catalogos\Index` (StageBACK Livewire) --
     * antes vivía inline en el controller. Validación deliberadamente liviana (ver el controller):
     * la clave natural es `required` + única al crear, el resto `nullable`; al editar, todo
     * `sometimes`/`nullable` (una columna `NOT NULL` sin default que se omita la rechaza Postgres,
     * no una regla de Laravel).
     */
    public static function reglasPara(string $tipo, bool $paraActualizar = false): array
    {
        $config = self::TIPOS[$tipo] ?? throw new \InvalidArgumentException("Catálogo desconocido: {$tipo}");

        $reglas = [];

        foreach ($config['columnas'] as $columna) {
            if ($paraActualizar) {
                $reglas[$columna] = ['sometimes', 'nullable'];

                continue;
            }

            $reglas[$columna] = in_array($columna, $config['unique_by'], true)
                ? ['required', Rule::unique($tipo, $columna)]
                : ['nullable'];
        }

        return $reglas;
    }
}
