<?php

namespace App\Support\Envios;

use App\Models\Pieza;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Modelo v14: tipo de envío y categoría de contenido de cada pieza.
 *
 * Las reglas viven en la base (`fn_pieza_valida_modo`, como en el modelo de datos): una guía no
 * mezcla aéreo y terrestre; la categoría decide si puede ir por avión o por tierra (peligroso y
 * pesado solo por tierra, frágil sobredimensionado solo por tierra, refrigerado por tierra solo en
 * servicios rápidos, animales vivos y artículos prohibidos no se aceptan); un sobre solo lleva
 * documentos; desde el peso mínimo de PESADO la pieza pasa a esa categoría. Acá se traducen sus
 * rechazos a errores de validación (422 en `piezas`) y se arma el catálogo efectivo de la empresa.
 */
class ReglasTransporte
{
    /** Crea la pieza; si la base la rechaza por una regla de transporte, 422 con el motivo. */
    public static function crearPieza(array $datos): Pieza
    {
        try {
            return Pieza::create($datos);
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === 'P0001') {
                throw ValidationException::withMessages(['piezas' => self::mensaje($e)]);
            }
            throw $e;
        }
    }

    /** Reglas de validación de los campos v14 de las piezas (`$prefijo` = "piezas.*."). */
    public static function reglas(string $prefijo = 'piezas.*.'): array
    {
        return [
            /** SOBRE, CAJA_AEREA o CAJA_TERRESTRE. */
            $prefijo.'tipo_envio' => ['nullable', 'string', Rule::exists('tipo_envio', 'codigo')->where('activo', true)],
            /** NORMAL, COMESTIBLE, REFRIGERADO, ELECTRONICO, PELIGROSO, PESADO, FRAGIL… */
            $prefijo.'categoria' => ['nullable', 'string', Rule::exists('categoria_contenido', 'codigo')],
            /** Artículo restringido (p. ej. baterías sueltas): puede obligar a ir por tierra. */
            $prefijo.'tipo_carga' => ['nullable', 'string', Rule::exists('tipo_carga', 'codigo')],
        ];
    }

    /** Tipos de envío y categorías con los ajustes de la empresa (lo que ven las apps). */
    public static function catalogo(): array
    {
        $ajustes = DB::table('categoria_contenido_empresa')->get()->keyBy('categoria');

        return [
            'tipos_envio' => DB::table('tipo_envio')->where('activo', true)->orderBy('modo_transporte')->orderBy('codigo')->get()
                ->map(fn ($t) => ['codigo' => $t->codigo, 'descripcion' => $t->descripcion, 'modo_transporte' => $t->modo_transporte,
                    'requiere_dimensiones' => (bool) $t->requiere_dimensiones, 'peso_maximo_kg' => $t->peso_maximo_kg !== null ? (float) $t->peso_maximo_kg : null])->values(),
            'categorias' => DB::table('categoria_contenido')->orderBy('orden')->get()->map(function ($c) use ($ajustes) {
                $a = $ajustes[$c->codigo] ?? null;
                $vv = fn (string $campo) => $a && $a->{$campo} !== null ? $a->{$campo} : ($c->{$campo} ?? null);

                return [
                    'codigo' => $c->codigo, 'descripcion' => $c->descripcion, 'etiqueta' => $c->etiqueta,
                    'aceptada' => (bool) ($a && $a->aceptada !== null ? $a->aceptada : $c->aceptada_por_defecto),
                    'admite_aereo' => (bool) $vv('admite_aereo'), 'admite_terrestre' => (bool) $vv('admite_terrestre'),
                    'requiere_embalaje_especial' => (bool) $c->requiere_embalaje_especial, 'requiere_declaracion' => (bool) $c->requiere_declaracion,
                    'foto_obligatoria_recojo' => (bool) $c->foto_obligatoria_recojo, 'categoria_seguro' => $c->categoria_seguro,
                    'peso_minimo_kg' => ($x = $vv('peso_minimo_kg')) !== null ? (float) $x : null, 'plazo_max_horas' => ($x = $vv('plazo_max_horas')) !== null ? (int) $x : null,
                    'largo_max_aereo_cm' => ($x = $vv('largo_max_aereo_cm')) !== null ? (float) $x : null,
                    'custodia_max_dias' => ($x = $vv('custodia_max_dias')) !== null ? (int) $x : null, 'notas' => $a?->notas,
                ];
            })->values(),
            /** No se transportan (inflamables, explosivos) o solo por tierra. */
            'articulos_restringidos' => DB::table('tipo_carga')->where(fn ($q) => $q->where('prohibida_total', true)->orWhere('prohibida_aerea', true))->orderBy('codigo')->get()
                ->map(fn ($t) => ['codigo' => $t->codigo, 'descripcion' => $t->descripcion, 'prohibido' => (bool) $t->prohibida_total, 'solo_terrestre' => (bool) $t->prohibida_aerea])->values(),
        ];
    }

    private static function mensaje(QueryException $e): string
    {
        $m = $e->errorInfo[2] ?? $e->getMessage();
        $m = preg_replace('/^ERROR:\s*/', '', strtok((string) $m, "\n"));

        return rtrim($m, '.').'.';
    }
}
