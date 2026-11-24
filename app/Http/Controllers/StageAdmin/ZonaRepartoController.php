<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\ZonaReparto;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · Zonas de reparto (solo admin): polígonos por sucursal en GeoJSON. Cada dirección y
 * cada guía toman su zona solas (triggers de la base); al crear, editar o desactivar una zona se
 * recalculan las direcciones y las guías en curso, y la respuesta dice cuántas cambiaron.
 *
 * Las usan: zonas habituales del personal (ADM-05), recargo "zona extendida" (ADM-09) y el ruteo.
 * No se borran (direcciones y guías apuntan a ellas): se desactivan.
 */
#[Group('Zonas de reparto', weight: 3)]
class ZonaRepartoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate(['sucursal_id' => ['sometimes', 'integer'], 'activa' => ['sometimes', 'boolean']]);

        $zonas = $this->consulta()
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->where('sucursal_id', $id))
            ->when(isset($filtros['activa']), fn ($q) => $q->where('activa', $request->boolean('activa')))
            ->orderBy('codigo')->get();

        return response()->json(['data' => $zonas->map(fn (ZonaReparto $z) => $this->json($z))]);
    }

    public function show(int $zona): JsonResponse
    {
        return response()->json(['data' => $this->json($this->consulta()->findOrFail($zona))]);
    }

    #[BodyParameter('codigo', type: 'string', description: 'Único, letras/números (ej. SCZ-N1).', required: true)]
    #[BodyParameter('nombre', type: 'string', required: true)]
    #[BodyParameter('sucursal_id', type: 'int', required: true)]
    #[BodyParameter('area', type: 'array{type: string, coordinates: list<mixed>}', description: 'GeoJSON Polygon o MultiPolygon (lng, lat; WGS84). El anillo tiene que cerrar.', required: true)]
    #[BodyParameter('es_extendida', type: 'bool', description: 'Aplica el recargo con condición "zona extendida".')]
    #[BodyParameter('activa', type: 'bool')]
    public function store(Request $request): JsonResponse
    {
        $datos = $this->validar($request);
        $zona = DB::transaction(function () use ($datos) {
            $zona = ZonaReparto::create([...$datos, 'area' => $this->areaSql($datos['area'])]);

            return [$zona, $this->recalcular()];
        });

        return response()->json(['data' => [...$this->json($this->consulta()->findOrFail($zona[0]->id)), 'reasignadas' => $zona[1]]], 201);
    }

    #[BodyParameter('codigo', type: 'string')]
    #[BodyParameter('nombre', type: 'string')]
    #[BodyParameter('sucursal_id', type: 'int')]
    #[BodyParameter('area', type: 'array{type: string, coordinates: list<mixed>}', description: 'GeoJSON Polygon o MultiPolygon.')]
    #[BodyParameter('es_extendida', type: 'bool')]
    #[BodyParameter('activa', type: 'bool', description: 'Desactivarla saca de la zona a sus direcciones (pasan a otra que las cubra, o a ninguna).')]
    public function update(Request $request, ZonaReparto $zona): JsonResponse
    {
        $datos = $this->validar($request, $zona);
        $reasignadas = DB::transaction(function () use ($zona, $datos) {
            $zona->update(isset($datos['area']) ? [...$datos, 'area' => $this->areaSql($datos['area'])] : $datos);

            return $this->recalcular();
        });

        return response()->json(['data' => [...$this->json($this->consulta()->findOrFail($zona->id)), 'reasignadas' => $reasignadas]]);
    }

    /** ¿En qué zona cae un punto? (mapa del mostrador, alta de direcciones). */
    public function ubicar(Request $request): JsonResponse
    {
        $datos = $request->validate(['lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180']]);
        $id = DB::selectOne('select fn_zona_de_punto(ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) as id', [$datos['lng'], $datos['lat']])->id;

        return response()->json(['data' => $id ? $this->json($this->consulta()->findOrFail($id), conArea: false) : null]);
    }

    private function validar(Request $request, ?ZonaReparto $zona = null): array
    {
        if ($request->has('codigo')) {
            $request->merge(['codigo' => Str::upper(trim((string) $request->input('codigo')))]);
        }
        $req = $zona ? 'sometimes' : 'required';
        $datos = $request->validate([
            'codigo' => [$req, 'string', 'max:10', 'regex:/^[A-Z0-9-]+$/', Rule::unique('zona_reparto', 'codigo')->ignore($zona?->id)],
            'nombre' => [$req, 'string', 'max:80'],
            'sucursal_id' => [$req, 'integer', Rule::exists('branches', 'id')],
            'area' => [$req, 'array'],
            'area.type' => ['required_with:area', Rule::in(['Polygon', 'MultiPolygon'])],
            'area.coordinates' => ['required_with:area', 'array', 'min:1'],
            'es_extendida' => ['sometimes', 'boolean'],
            'activa' => ['sometimes', 'boolean'],
        ], ['codigo.unique' => 'Ya hay una zona con ese código.', 'area.type.in' => 'El área tiene que ser un GeoJSON Polygon o MultiPolygon.']);

        if (isset($datos['area'])) {
            $this->exigirGeometriaValida($datos['area']);
        }

        return $datos;
    }

    private function exigirGeometriaValida(array $geojson): void
    {
        try {
            $r = DB::selectOne('select ST_IsValid(g) as valida, ST_IsValidReason(g) as motivo from (select ST_GeomFromGeoJSON(?) as g) x', [json_encode($geojson)]);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['area' => 'El GeoJSON del área no se pudo leer (revisá las coordenadas: [lng, lat] y anillos cerrados).']);
        }
        if (! $r->valida) {
            throw ValidationException::withMessages(['area' => "El polígono no es válido: {$r->motivo}."]);
        }
    }

    private function areaSql(array $geojson)
    {
        return DB::raw('ST_Multi(ST_SetSRID(ST_GeomFromGeoJSON('.DB::getPdo()->quote(json_encode($geojson)).'), 4326))::geography');
    }

    /** Recalcula la zona de las direcciones y de las guías todavía no entregadas/anuladas. @return int cuántas cambiaron */
    private function recalcular(): int
    {
        $direcciones = DB::update('update direccion set zona_reparto_id = fn_zona_de_punto(punto)
            where deleted_at is null and zona_reparto_id is distinct from fn_zona_de_punto(punto)');
        $guias = DB::update("update guia set zona_entrega_id = coalesce(fn_zona_de_punto(punto_entrega), (select d.zona_reparto_id from direccion d where d.id = guia.direccion_entrega_id))
            where estado not in ('ENT', 'ANU', 'DEV')
              and zona_entrega_id is distinct from coalesce(fn_zona_de_punto(punto_entrega), (select d.zona_reparto_id from direccion d where d.id = guia.direccion_entrega_id))");

        return $direcciones + $guias;
    }

    private function consulta()
    {
        // `select` antes que `withCount`: si no, el select pisa la columna del conteo.
        return ZonaReparto::query()->with('sucursal:id,abreviatura,name')
            ->select('zona_reparto.*')->selectRaw('ST_AsGeoJSON(area) as geojson, round((ST_Area(area) / 1000000)::numeric, 3) as km2')
            ->withCount('direcciones');
    }

    private function json(ZonaReparto $z, bool $conArea = true): array
    {
        return [
            'id' => $z->id, 'codigo' => $z->codigo, 'nombre' => $z->nombre,
            'sucursal' => $z->sucursal ? ['id' => $z->sucursal->id, 'abreviatura' => $z->sucursal->abreviatura, 'nombre' => $z->sucursal->name] : null,
            'es_extendida' => $z->es_extendida, 'activa' => $z->activa,
            'km2' => $z->km2 !== null ? (float) $z->km2 : null,
            'direcciones' => (int) $z->direcciones_count,
            ...($conArea ? ['area' => $z->geojson ? json_decode($z->geojson, true) : null] : []),
        ];
    }
}
