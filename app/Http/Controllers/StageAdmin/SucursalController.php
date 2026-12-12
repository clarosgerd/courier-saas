<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Support\Calendario\Calendario;
use App\Support\Log\ModoSimplificado;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * StageADMIN · ADM-03 Sucursales y hubs (solo admin). Una sucursal no se borra (tiene guías,
 * almacenes, usuarios colgando): se desactiva con `activa: false`.
 *
 * `horarios` reemplaza todas las franjas cuando viene en el cuerpo; puede haber varias por día
 * (turno partido) pero no superpuestas. Un día sin franjas = cerrado.
 */
#[Group('ADM-03 Sucursales y hubs', weight: 3)]
class SucursalController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'activa' => ['sometimes', 'boolean'],
            'tipo' => ['sometimes', Rule::in(Branch::TIPOS)],
            'ciudad_id' => ['sometimes', 'integer'],
            'q' => ['sometimes', 'string', 'max:80'],
        ]);

        $sucursales = $this->consulta()
            ->when(isset($filtros['activa']), fn ($q) => $q->where('activa', $request->boolean('activa')))
            ->when($filtros['tipo'] ?? null, fn ($q, $tipo) => $q->where('tipo', $tipo))
            ->when($filtros['ciudad_id'] ?? null, fn ($q, $id) => $q->where('ciudad_id', $id))
            ->when($filtros['q'] ?? null, fn ($q, $texto) => $q->where(fn ($w) => $w
                ->where('name', 'ilike', "%{$texto}%")->orWhere('abreviatura', 'ilike', "%{$texto}%")))
            ->orderByDesc('activa')->orderBy('abreviatura')->orderBy('name')
            ->get();

        return response()->json(['data' => $sucursales->map(fn (Branch $b) => $this->json($b))]);
    }

    /** Con `control`: el estado de control del modo de operación (diferencias, escalamiento, controles mínimos). */
    public function show(int $sucursal): JsonResponse
    {
        $b = $this->consulta()->findOrFail($sucursal);

        return response()->json(['data' => $this->json($b) + ['control' => app(ModoSimplificado::class)->control($b)]]);
    }

    #[BodyParameter('abreviatura', type: 'string', description: '2 a 6 letras o números, única (ej. SCZ1).', required: true)]
    #[BodyParameter('nombre', type: 'string', required: true)]
    #[BodyParameter('tipo', type: '\'OFICINA\'|\'HUB\'|\'ALMACEN\'|\'AEROPUERTO\'|\'AGENCIA\'', required: true)]
    #[BodyParameter('ciudad_id', type: 'int', description: 'Ciudad del catálogo (GET /admin/catalogos).', required: true)]
    #[BodyParameter('direccion', type: 'string', required: true)]
    #[BodyParameter('telefono', type: 'string|null')]
    #[BodyParameter('email', type: 'string|null')]
    #[BodyParameter('lat', type: 'float|null', description: 'Latitud; va junto con lng.')]
    #[BodyParameter('lng', type: 'float|null', description: 'Longitud; va junto con lat.')]
    #[BodyParameter('activa', type: 'bool')]
    #[BodyParameter('es_hub_transito', type: 'bool')]
    #[BodyParameter('horarios', type: 'list<array{dia_semana: int, desde: string, hasta: string}>', description: 'Reemplaza todas las franjas. dia_semana 1 = lunes ... 7 = domingo; desde/hasta HH:MM; sin superponerse.')]
    public function store(Request $request): JsonResponse
    {
        $datos = $this->validar($request);

        $id = DB::transaction(function () use ($datos) {
            $branch = Branch::create($this->atributos($datos));
            $this->guardarHorarios($branch, $datos['horarios'] ?? []);

            return $branch->id;
        });

        return response()->json(['data' => $this->json($this->consulta()->findOrFail($id))], 201);
    }

    #[BodyParameter('abreviatura', type: 'string', description: '2 a 6 letras o números, única (ej. SCZ1).')]
    #[BodyParameter('nombre', type: 'string')]
    #[BodyParameter('tipo', type: '\'OFICINA\'|\'HUB\'|\'ALMACEN\'|\'AEROPUERTO\'|\'AGENCIA\'')]
    #[BodyParameter('ciudad_id', type: 'int', description: 'Ciudad del catálogo (GET /admin/catalogos).')]
    #[BodyParameter('direccion', type: 'string')]
    #[BodyParameter('telefono', type: 'string|null')]
    #[BodyParameter('email', type: 'string|null')]
    #[BodyParameter('lat', type: 'float|null', description: 'Latitud; va junto con lng.')]
    #[BodyParameter('lng', type: 'float|null', description: 'Longitud; va junto con lat.')]
    #[BodyParameter('activa', type: 'bool')]
    #[BodyParameter('es_hub_transito', type: 'bool')]
    #[BodyParameter('horarios', type: 'list<array{dia_semana: int, desde: string, hasta: string}>', description: 'Reemplaza todas las franjas. dia_semana 1 = lunes ... 7 = domingo; desde/hasta HH:MM; sin superponerse.')]
    public function update(Request $request, int $sucursal): JsonResponse
    {
        $branch = Branch::findOrFail($sucursal);
        $datos = $this->validar($request, $branch);

        DB::transaction(function () use ($branch, $datos) {
            $branch->update($this->atributos($datos, $branch));
            if (array_key_exists('horarios', $datos)) {
                $this->guardarHorarios($branch, $datos['horarios']);
            }
        });

        return response()->json(['data' => $this->json($this->consulta()->findOrFail($branch->id))]);
    }

    private function validar(Request $request, ?Branch $branch = null): array
    {
        $request->merge(array_filter(['abreviatura' => $request->has('abreviatura') ? Str::upper(trim((string) $request->input('abreviatura'))) : null]));
        $requerido = $branch ? 'sometimes' : 'required';

        $validator = validator($request->all(), [
            'abreviatura' => [$requerido, 'string', 'regex:/^[A-Z0-9]{2,6}$/', Rule::unique('branches', 'abreviatura')->ignore($branch?->id)],
            'nombre' => [$requerido, 'string', 'max:80'],
            'tipo' => [$requerido, Rule::in(Branch::TIPOS)],
            'ciudad_id' => [$requerido, 'integer', Rule::exists('ciudad', 'id')],
            'direccion' => [$requerido, 'string', 'max:255'],
            'telefono' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'lat' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'activa' => ['sometimes', 'boolean'],
            'es_hub_transito' => ['sometimes', 'boolean'],
            /** COMPLETO (stickers y escaneo) o SIMPLIFICADO (rótulo a mano, manifiestos automáticos, recepción teórica con controles). */
            'modo_operacion' => ['sometimes', Rule::in(['COMPLETO', 'SIMPLIFICADO'])],
            // Facturación: código de sucursal y punto de venta en el SIN (los da el SIN/ERPbo).
            'sin_codigo_sucursal' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:9999'],
            'sin_punto_venta' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:9999'],
            'horarios' => ['sometimes', 'array', 'max:21'],
            'horarios.*.dia_semana' => ['required', 'integer', 'between:1,7'],
            'horarios.*.desde' => ['required', 'date_format:H:i'],
            'horarios.*.hasta' => ['required', 'date_format:H:i'],
        ], [
            'abreviatura.regex' => 'La abreviatura va de 2 a 6 letras o números, sin espacios (ej. SCZ1).',
            'abreviatura.unique' => 'Esa abreviatura ya la usa otra sucursal.',
        ]);

        $validator->after(function (Validator $v) use ($request) {
            $porDia = collect($request->input('horarios', []))->filter(fn ($h) => is_array($h))->groupBy('dia_semana');
            foreach ($porDia as $dia => $franjas) {
                $ordenadas = $franjas->sortBy('desde')->values();
                foreach ($ordenadas as $i => $franja) {
                    if (($franja['hasta'] ?? '') <= ($franja['desde'] ?? '')) {
                        $v->errors()->add('horarios', "Día {$dia}: el horario {$franja['desde']}–{$franja['hasta']} termina antes de empezar.");
                    } elseif ($i > 0 && $franja['desde'] < $ordenadas[$i - 1]['hasta']) {
                        $v->errors()->add('horarios', "Día {$dia}: los horarios se superponen.");
                    }
                }
            }
        });

        return $validator->validate();
    }

    private function atributos(array $datos, ?Branch $branch = null): array
    {
        $atributos = collect($datos)->only(['abreviatura', 'tipo', 'ciudad_id', 'telefono', 'email', 'activa', 'es_hub_transito', 'modo_operacion', 'sin_codigo_sucursal', 'sin_punto_venta'])->all();
        if (array_key_exists('nombre', $datos)) {
            $atributos['name'] = $datos['nombre'];
        }
        if (array_key_exists('direccion', $datos)) {
            $atributos['address'] = $datos['direccion'];
        }
        if (array_key_exists('ciudad_id', $datos)) {
            // `city` (texto) es la columna vieja que todavía leen guías/almacén.
            $atributos['city'] = Ciudad::whereKey($datos['ciudad_id'])->value('nombre');
        }
        if (array_key_exists('lat', $datos)) {
            $atributos['location'] = $datos['lat'] === null ? null
                : DB::raw(sprintf('ST_SetSRID(ST_MakePoint(%F, %F), 4326)::geography', (float) $datos['lng'], (float) $datos['lat']));
        }

        return $atributos;
    }

    private function guardarHorarios(Branch $branch, array $horarios): void
    {
        $branch->horarios()->delete();
        foreach ($horarios as $h) {
            $branch->horarios()->create(['dia_semana' => $h['dia_semana'], 'hora_desde' => $h['desde'], 'hora_hasta' => $h['hasta']]);
        }
    }

    private function consulta()
    {
        return Branch::query()
            ->select('branches.*')
            ->selectRaw('ST_Y(location::geometry) as lat, ST_X(location::geometry) as lng')
            ->with(['ciudad:id,nombre', 'horarios'])
            ->withCount('usuarios');
    }

    private function json(Branch $b): array
    {
        $hoy = $b->horarios->where('dia_semana', now(Calendario::ZONA)->dayOfWeekIso)
            ->map(fn ($h) => substr($h->hora_desde, 0, 5).'–'.substr($h->hora_hasta, 0, 5))->implode(', ');

        return [
            'id' => $b->id,
            'abreviatura' => $b->abreviatura,
            'nombre' => $b->name,
            'tipo' => $b->tipo,
            'ciudad' => $b->ciudad ? ['id' => $b->ciudad->id, 'nombre' => $b->ciudad->nombre] : null,
            'direccion' => $b->address,
            'telefono' => $b->telefono,
            'email' => $b->email,
            'lat' => $b->lat !== null ? (float) $b->lat : null,
            'lng' => $b->lng !== null ? (float) $b->lng : null,
            'activa' => $b->activa,
            'es_hub_transito' => $b->es_hub_transito,
            'modo_operacion' => $b->modo_operacion ?? 'COMPLETO',
            /** Escalamiento automático: hasta esta fecha la recepción tiene que ser física (y por qué). */
            'recepcion_fisica_hasta' => $b->recepcion_fisica_hasta ? substr((string) $b->recepcion_fisica_hasta, 0, 10) : null,
            'motivo_escalamiento' => $b->motivo_escalamiento,
            'horarios' => $b->horarios->map(fn ($h) => [
                'dia_semana' => $h->dia_semana, 'desde' => substr($h->hora_desde, 0, 5), 'hasta' => substr($h->hora_hasta, 0, 5),
            ])->values(),
            'horario_hoy' => $hoy !== '' ? $hoy : null,
            'usuarios_count' => $b->usuarios_count,
            /** Código de sucursal y punto de venta en el SIN (facturación); null = sin configurar. */
            'sin_codigo_sucursal' => $b->sin_codigo_sucursal,
            'sin_punto_venta' => $b->sin_punto_venta,
        ];
    }
}
