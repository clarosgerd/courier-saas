<?php

namespace App\Http\Controllers\StageCli;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Servicio;
use App\Models\TarifaSeguro;
use App\Models\TipoDocumento;
use App\Models\TipoEmbalaje;
use App\Models\ZonaReparto;
use App\Support\Envios\ReglasTransporte;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * StageCLI · catálogos que usan las pantallas del cliente (cotizador, pre-guía, libreta): ciudades,
 * sucursales con horario y ubicación, tipos de embalaje, documentos, servicios que puede contratar y
 * categorías de seguro. También "¿en qué zona cae este punto?" para el mapa.
 */
#[Group('CLI-00 Catálogos', weight: 0)]
class CatalogoController extends CliController
{
    public function index(Request $request): JsonResponse
    {
        $sucursales = Branch::with(['horarios' => fn ($q) => $q->orderBy('dia_semana')->orderBy('hora_desde')])
            ->select('branches.*')->selectRaw('ST_Y(location::geometry) as lat, ST_X(location::geometry) as lng')
            // Sin los warehouses del exterior (StageBOX): el cliente no lleva ni retira nada ahí.
            ->where('activa', true)->where(fn ($q) => $q->whereNull('tipo')->orWhere('tipo', '<>', 'WAREHOUSE'))->orderBy('name')->get();

        return response()->json(['data' => [
            'ciudades' => Ciudad::where('activo', true)->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'departamento']),
            /** Para "Lo llevo a una sucursal" y "Entregar en sucursal". */
            'sucursales' => $sucursales->map(fn (Branch $b) => [
                'id' => $b->id, 'abreviatura' => $b->abreviatura, 'nombre' => $b->name, 'ciudad_id' => $b->ciudad_id,
                'direccion' => $b->address, 'telefono' => $b->telefono,
                'lat' => $b->lat !== null ? (float) $b->lat : null, 'lng' => $b->lng !== null ? (float) $b->lng : null,
                'horarios' => $b->horarios->map(fn ($h) => [
                    'dia_semana' => (int) $h->dia_semana, 'desde' => substr((string) $h->hora_desde, 0, 5), 'hasta' => substr((string) $h->hora_hasta, 0, 5),
                ])->values(),
            ])->values(),
            /** SOBRE: sin medidas, solo peso (hasta `peso_maximo_kg`). */
            'tipos_embalaje' => TipoEmbalaje::orderBy('codigo')->get(['codigo', 'descripcion', 'requiere_dimensiones', 'peso_maximo_kg'])
                ->map(fn ($t) => [...$t->toArray(), 'peso_maximo_kg' => $t->peso_maximo_kg !== null ? (float) $t->peso_maximo_kg : null]),
            'tipos_documento' => TipoDocumento::orderBy('codigo')->get(['codigo', 'descripcion']),
            // Modelo v14: tipos de envío (sobre, caja aérea, caja terrestre), categorías de contenido con lo
            // que admiten (aéreo, terrestre) y artículos prohibidos o solo por tierra.
            ...ReglasTransporte::catalogo(),
            /** Los que puede contratar (los que requieren habilitación, una vez habilitados: ver `/cli/servicios`). */
            'servicios' => Servicio::paraCliente($this->cliente($request))->orderBy('nombre')->get()->map(fn (Servicio $s) => [
                'id' => $s->id, 'codigo' => $s->codigo, 'nombre' => $s->nombre, 'ambito' => $s->ambito, 'tipo_carga' => $s->tipo_carga,
                'horas_compromiso' => $s->horas_compromiso, 'admite_seguro' => (bool) $s->admite_seguro,
                'permite_ventana_entrega' => (bool) $s->permite_ventana_entrega,
                'permite_cambio_fecha' => (bool) $s->permite_cambio_fecha, 'permite_cambio_lugar' => (bool) $s->permite_cambio_lugar,
            ])->values(),
            /** ELECTRONICO (con artículos), FRAGIL o GENERAL: prima = valor × tasa (mínimo `prima_minima`). */
            'seguros' => TarifaSeguro::where('activa', true)->orderBy('categoria')->get()->map(fn (TarifaSeguro $t) => [
                'categoria' => $t->categoria, 'tasa' => (float) $t->tasa, 'prima_minima' => (float) $t->prima_minima,
                'valor_max_asegurable' => $t->valor_max_asegurable !== null ? (float) $t->valor_max_asegurable : null,
            ])->values(),
        ]]);
    }

    /** Zona de reparto de un punto del mapa ("Zona Z07 – Equipetrol"); `zona: null` = fuera de cobertura. */
    public function ubicar(Request $request): JsonResponse
    {
        $d = $request->validate(['lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180']]);
        $id = DB::selectOne('select fn_zona_de_punto(ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) as id', [$d['lng'], $d['lat']])->id;
        $zona = $id ? ZonaReparto::find($id) : null;

        return response()->json(['data' => [
            'cobertura' => (bool) $zona,
            'zona' => $zona ? ['id' => $zona->id, 'codigo' => $zona->codigo, 'nombre' => $zona->nombre, 'es_extendida' => (bool) $zona->es_extendida] : null,
        ]]);
    }
}
