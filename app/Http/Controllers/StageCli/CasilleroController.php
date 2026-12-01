<?php

namespace App\Http\Controllers\StageCli;

use App\Models\Casillero;
use App\Models\Prealerta;
use App\Support\Box\Casilleros;
use App\Support\Box\CotizadorBox;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageCLI · Mi casillero (StageBOX): compras en EE. UU. que el courier trae a Bolivia.
 *
 * El cliente abre su casillero eligiendo la sucursal donde retira y recibe su código (BOX1234) y la
 * dirección del warehouse de Miami para poner en la tienda. Antes de que llegue cada compra carga
 * su prealerta (tienda, tracking, contenido, valor en USD y, si tiene, la factura): así el
 * paquete se identifica al llegar. Puede corregirla o anularla hasta que el paquete llegue.
 */
#[Group('CLI-19 Mi casillero', weight: 19)]
class CasilleroController extends CliController
{
    public function __construct(private Casilleros $casilleros) {}

    /** Mi casillero (`data` null si todavía no abrí uno), con la dirección de compra, la tarifa y el tipo de cambio. */
    public function show(Request $request): JsonResponse
    {
        $c = Casillero::where('cliente_id', $this->cliente($request)->id)->first();

        return response()->json(['data' => $c ? Casilleros::json($c, true) + ['tipo_cambio' => CotizadorBox::tipoCambio()] : null]);
    }

    public function abrir(Request $request): JsonResponse
    {
        $d = $request->validate([
            /** Sucursal de Bolivia donde retira sus compras. */
            'sucursal_destino_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('activa', true)],
        ]);

        return response()->json(['data' => Casilleros::json($this->casilleros->abrir($this->cliente($request), $d['sucursal_destino_id']), true)], 201);
    }

    public function prealertas(Request $request): JsonResponse
    {
        $c = $this->casillero($request);

        return response()->json(['data' => Prealerta::where('casillero_id', $c->id)->where('estado', '<>', 'CANCELADA')->orderByDesc('id')->limit(200)->get()
            ->map(fn ($p) => Casilleros::prealertaJson($p))]);
    }

    /** Cargar una prealerta (multipart si va la factura). */
    public function prealertar(Request $request): JsonResponse
    {
        $d = $request->validate($this->reglas(true));

        return response()->json(['data' => Casilleros::prealertaJson($this->casilleros->prealertar($this->casillero($request), $d, $request->file('factura')))], 201);
    }

    /** Corregir una prealerta mientras el paquete no llegó. */
    public function editar(Request $request, int $prealerta): JsonResponse
    {
        $d = $request->validate($this->reglas(false));

        return response()->json(['data' => Casilleros::prealertaJson($this->casilleros->editar($this->propia($request, $prealerta), $d, $request->file('factura')))]);
    }

    public function anular(Request $request, int $prealerta): JsonResponse
    {
        $this->casilleros->anular($this->propia($request, $prealerta));

        return response()->json(['data' => ['id' => $prealerta, 'estado' => 'CANCELADA']]);
    }

    private function casillero(Request $request): Casillero
    {
        return Casillero::where('cliente_id', $this->cliente($request)->id)->first()
            ?? abort(response()->json(['message' => 'Todavía no abriste tu casillero.', 'codigo' => 'SIN_CASILLERO'], 404));
    }

    private function propia(Request $request, int $id): Prealerta
    {
        return Prealerta::where('casillero_id', $this->casillero($request)->id)->findOrFail($id);
    }

    private function reglas(bool $crear): array
    {
        $req = $crear ? 'required' : 'sometimes';

        return [
            'tienda' => [$req, 'string', 'max:80'],
            /** UPS, USPS, FedEx, Amazon… */
            'transportista_ext' => ['nullable', 'string', 'max:20'],
            /** Tracking de la tienda o del transportista en EE. UU. */
            'tracking' => [$req, 'string', 'min:6', 'max:60'],
            'contenido' => [$req, 'string', 'max:200'],
            'valor_usd' => [$req, 'numeric', 'min:0', 'max:100000'],
            'categoria' => ['sometimes', Rule::in(Casilleros::categorias())],
            'factura' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:6144'],
        ];
    }
}
