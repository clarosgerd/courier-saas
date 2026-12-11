<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\FacturacionConcepto;
use App\Support\Facturacion\CodigosSin;
use App\Support\Facturacion\ColaFacturas;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\ErpboError;
use App\Support\Facturacion\FacturadorNoDisponible;
use App\Support\ParametrosEmpresa;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-13 Facturación → Códigos SIN: lo que el SIN exige en cada factura y la empresa
 * configura una vez (con los catálogos de ERPbo):
 *
 * - `general`: actividad económica, producto SIN y unidad de medida por defecto, y la sucursal/punto
 *   de venta del SIN para lo que no se cobra en una sucursal (corte mensual, venta de cupones).
 * - `conceptos`: otra actividad, producto o descripción para un concepto (flete, almacenaje...),
 *   para todos los servicios o solo para uno.
 * - `sucursales`: el código de sucursal y punto de venta del SIN de cada sucursal.
 *
 * Mientras falte algo, las facturas quedan PENDIENTES con lo que falta (`faltantes`).
 */
#[Group('ADM-13 Facturación ERPbo', weight: 13)]
class FacturacionSinController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->datos()]);
    }

    public function update(Request $request): JsonResponse
    {
        $general = ParametrosEmpresa::CATALOGO['facturacion'];
        $d = $request->validate([
            'general' => ['sometimes', 'array:'.implode(',', array_keys($general))],
            ...collect($general)->mapWithKeys(fn ($def, $clave) => ["general.{$clave}" => ['sometimes', ...$def['reglas']]])->all(),
            'conceptos' => ['sometimes', 'array', 'max:200'],
            'conceptos.*.concepto' => ['required', Rule::in(array_keys(CodigosSin::CONCEPTOS))],
            'conceptos.*.servicio_id' => ['nullable', 'integer', Rule::exists('servicio', 'id')],
            'conceptos.*.actividad' => ['nullable', 'regex:/^\d{4,10}$/'],
            'conceptos.*.codigo_producto_sin' => ['nullable', 'integer', 'min:1'],
            'conceptos.*.codigo_producto' => ['nullable', 'string', 'max:50'],
            'conceptos.*.unidad_medida' => ['nullable', 'integer', 'min:1'],
            'conceptos.*.descripcion' => ['nullable', 'string', 'max:200'],
            'sucursales' => ['sometimes', 'array'],
            'sucursales.*.id' => ['required', 'integer', Rule::exists('branches', 'id')],
            'sucursales.*.sin_codigo_sucursal' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'sucursales.*.sin_punto_venta' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], ['conceptos.*.actividad.regex' => 'La actividad económica son solo números.']);

        $claves = collect($d['conceptos'] ?? [])->map(fn ($c) => $c['concepto'].'|'.($c['servicio_id'] ?? 0));
        if ($claves->duplicates()->isNotEmpty()) {
            return response()->json(['message' => 'Hay un concepto repetido para el mismo servicio.', 'errors' => ['conceptos' => ['Hay un concepto repetido para el mismo servicio.']]], 422);
        }

        DB::transaction(function () use ($d) {
            if (isset($d['general'])) {
                ParametrosEmpresa::guardar(['facturacion' => $d['general']]);
            }
            if (array_key_exists('conceptos', $d)) {
                FacturacionConcepto::query()->delete();
                foreach ($d['conceptos'] as $c) {
                    FacturacionConcepto::create(collect($c)->only(['concepto', 'servicio_id', 'actividad', 'codigo_producto_sin', 'codigo_producto', 'unidad_medida', 'descripcion'])
                        ->map(fn ($v) => $v === '' ? null : $v)->all());
                }
            }
            foreach ($d['sucursales'] ?? [] as $s) {
                Branch::whereKey($s['id'])->update(['sin_codigo_sucursal' => $s['sin_codigo_sucursal'] ?? null, 'sin_punto_venta' => $s['sin_punto_venta'] ?? null]);
            }
        });
        // Las facturas que esperaban esta configuración vuelven a la cola.
        app(ColaFacturas::class)->reencolarConfiguracion();

        return response()->json(['data' => $this->datos()]);
    }

    /**
     * Un catálogo de ERPbo con las credenciales de la empresa (en caché 12 h): `actividades`,
     * `productos_sin` (con su actividad), `sucursales`, `unidades_medida`, `metodos_pago`,
     * `documentos_identidad`, `monedas`, `motivos` o `sectores`. 409 si la empresa no cargó sus
     * credenciales de ERPbo; 502 si ERPbo no responde o rechaza el pedido.
     */
    public function catalogo(Request $request, string $catalogo): JsonResponse
    {
        $cliente = ErpboCliente::deEmpresa();
        if (! $cliente) {
            return response()->json(['message' => 'Cargá primero las credenciales de ERPbo en Integraciones.', 'code' => 'ERPBO_NO_CONFIGURADO'], 409);
        }
        try {
            /** @var list<array{codigo: string, descripcion: string, actividad?: string}> $items */
            $items = $cliente->catalogo($catalogo, fresco: $request->boolean('fresco'));
        } catch (ErpboError|FacturadorNoDisponible $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'ERPBO_ERROR'], 502);
        }

        return response()->json(['data' => $items]);
    }

    private function datos(): array
    {
        $general = ParametrosEmpresa::todos()['facturacion'];
        $sucursales = Branch::where('activa', true)->orderBy('name')->get(['id', 'abreviatura', 'name', 'sin_codigo_sucursal', 'sin_punto_venta']);
        $codigos = app(CodigosSin::class);
        $sinActividad = $sinProducto = [];
        foreach (CodigosSin::CONCEPTOS as $concepto => $info) {
            $c = $codigos->linea($concepto, null);
            if (! $c['actividad']) {
                $sinActividad[] = $info['nombre'];
            }
            if (! $c['codigo_producto_sin']) {
                $sinProducto[] = $info['nombre'];
            }
        }
        $total = count(CodigosSin::CONCEPTOS);
        $faltantes = [];
        if ($sinActividad) {
            $faltantes[] = count($sinActividad) === $total
                ? 'Falta la actividad económica por defecto.'
                : 'Falta la actividad económica de: '.implode(', ', $sinActividad).'.';
        }
        if ($sinProducto) {
            $faltantes[] = count($sinProducto) === $total
                ? 'Falta el producto del SIN por defecto.'
                : 'Falta el producto del SIN de: '.implode(', ', $sinProducto).'.';
        }
        if (! ParametrosEmpresa::valor('datos', 'email')) {
            $faltantes[] = 'Falta el correo de la empresa (Empresa → Datos): ERPbo exige un correo en cada factura y se usa cuando el comprador no da el suyo.';
        }
        $sinCodigo = $sucursales->whereNull('sin_codigo_sucursal')->pluck('name');
        if ($sinCodigo->isNotEmpty()) {
            $faltantes[] = 'Sucursales sin su código de sucursal del SIN: '.$sinCodigo->implode(', ').'.';
        }

        return [
            /** Parámetros `facturacion.*`: actividad, codigo_producto_sin, unidad_medida, sucursal_matriz, punto_venta_matriz. */
            'general' => $general,
            /** Conceptos que se facturan, con la descripción por defecto (`{referencia}` = número de guía o cupón). */
            'conceptos_disponibles' => collect(CodigosSin::CONCEPTOS)->map(fn ($c, $k) => ['concepto' => $k, 'nombre' => $c['nombre'], 'plantilla' => $c['plantilla']])->values(),
            'conceptos' => FacturacionConcepto::with('servicio:id,nombre')->orderBy('concepto')->orderBy('servicio_id')->get()->map(fn (FacturacionConcepto $c) => [
                'id' => $c->id, 'concepto' => $c->concepto, 'servicio' => $c->servicio ? ['id' => $c->servicio->id, 'nombre' => $c->servicio->nombre] : null,
                'actividad' => $c->actividad, 'codigo_producto_sin' => $c->codigo_producto_sin, 'codigo_producto' => $c->codigo_producto,
                'unidad_medida' => $c->unidad_medida, 'descripcion' => $c->descripcion,
            ])->values(),
            'sucursales' => $sucursales->map(fn (Branch $b) => [
                'id' => $b->id, 'abreviatura' => $b->abreviatura, 'nombre' => $b->name,
                'sin_codigo_sucursal' => $b->sin_codigo_sucursal, 'sin_punto_venta' => $b->sin_punto_venta,
            ])->values(),
            /** Lo que falta para poder emitir (vacío = completo). */
            'faltantes' => array_values(array_unique($faltantes)),
            /** Si la empresa cargó sus credenciales de ERPbo (sin ellas no hay catálogos). */
            'erpbo_configurado' => ErpboCliente::deEmpresa() !== null,
            'driver' => config('services.facturacion.driver'),
        ];
    }
}
