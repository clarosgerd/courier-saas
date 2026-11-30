<?php

namespace App\Http\Controllers\Box;

use App\Http\Controllers\Controller;
use App\Models\Casillero;
use App\Models\Cliente;
use App\Models\Prealerta;
use App\Support\Box\Casilleros;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageBOX · Casilleros.
 *
 * Clientes con su código de casillero (BOX1234), ciudad de entrega en Bolivia, tarifa y estado; con
 * los paquetes del mes y las prealertas pendientes. Alta para un cliente existente o nuevo (nombre,
 * CI, celular). El cliente también puede abrir el suyo desde StageCLI (`POST /cli/casillero`).
 */
#[Group('BOX-06 Casilleros', weight: 6)]
class CasilleroController extends Controller
{
    public function __construct(private Casilleros $casilleros) {}

    #[QueryParameter('q', type: 'string', description: 'Código BOX, nombre, CI/NIT o celular.')]
    #[QueryParameter('estado', type: 'string', description: 'ACTIVO o SUSPENDIDO.')]
    #[QueryParameter('ciudad_id', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:60'], 'estado' => ['nullable', Rule::in(['ACTIVO', 'SUSPENDIDO'])], 'ciudad_id' => ['nullable', 'integer']]);
        $q = trim((string) ($f['q'] ?? ''));
        $lista = Casillero::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereRaw('upper(codigo) = upper(?)', [$q])
                ->orWhereHas('cliente', fn ($c) => $c->where('nombre', 'ilike', "%{$q}%")->orWhere('nro_documento', $q)->orWhere('nit', $q)->orWhere('celular', $q))))
            ->when($f['estado'] ?? null, fn ($w, $e) => $w->where('estado', $e))
            ->when($f['ciudad_id'] ?? null, fn ($w, $c) => $w->where('ciudad_id', $c))
            ->orderBy('codigo')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn (Casillero $c) => Casilleros::json($c))]);
    }

    /** Abrir un casillero: a un cliente existente o creando el cliente (persona). */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'cliente_id' => ['required_without:cliente', 'nullable', 'integer', 'exists:cliente,id'],
            'cliente' => ['required_without:cliente_id', 'nullable', 'array'], 'cliente.nombre' => ['required_with:cliente', 'string', 'max:150'],
            'cliente.documento' => ['required_with:cliente', 'string', 'max:20'], 'cliente.celular' => ['required_with:cliente', 'string', 'max:20'],
            'cliente.email' => ['nullable', 'email', 'max:150'],
            /** Ciudad de entrega en Bolivia. */
            'ciudad_id' => ['required', 'integer', 'exists:ciudad,id'],
            /** Sin tarifa: la aérea activa más barata. */
            'tarifa_id' => ['nullable', 'integer', Rule::exists('box_tarifa', 'id')->where('activa', true)],
        ]);
        $cliente = isset($d['cliente_id']) ? Cliente::findOrFail($d['cliente_id'])
            : (Cliente::where('nro_documento', $d['cliente']['documento'])->first() ?? Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => $d['cliente']['nombre'],
                'nro_documento' => $d['cliente']['documento'], 'celular' => $d['cliente']['celular'], 'email' => $d['cliente']['email'] ?? null, 'canal_alta' => 'ADMIN']));

        return response()->json(['data' => Casilleros::json($this->casilleros->abrir($cliente, $d['ciudad_id'], $d['tarifa_id'] ?? null), true)], 201);
    }

    /** Con la dirección de compra y sus prealertas. */
    public function show(Casillero $casillero): JsonResponse
    {
        return response()->json(['data' => Casilleros::json($casillero, true) + [
            'prealertas' => Prealerta::where('casillero_id', $casillero->id)->orderByDesc('id')->limit(100)->get()->map(fn ($p) => Casilleros::prealertaJson($p)),
        ]]);
    }

    /** Cambiar ciudad de entrega, tarifa o estado (suspender / reactivar). */
    public function update(Request $request, Casillero $casillero): JsonResponse
    {
        $d = $request->validate([
            'ciudad_id' => ['sometimes', 'integer', 'exists:ciudad,id'],
            'tarifa_id' => ['sometimes', 'nullable', 'integer', Rule::exists('box_tarifa', 'id')->where('activa', true)],
            'estado' => ['sometimes', Rule::in(['ACTIVO', 'SUSPENDIDO'])],
        ]);
        $casillero->update($d);

        return response()->json(['data' => Casilleros::json($casillero->refresh(), true)]);
    }
}
