<?php

namespace App\Support\Empresa;

use App\Http\Controllers\StageAdmin\ReglaExcepcionController;
use App\Models\ReglaExcepcion;
use App\Models\TarifaSeguro;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * StageADMIN · puesta en marcha de una empresa: qué falta configurar para operar, con su estado y a
 * qué pantalla (endpoint) ir. Lo que tiene un valor por defecto razonable (reglas de excepción,
 * tarifas de seguro base) se aplica con un botón; lo demás es del negocio (tarifas, red, personal).
 *
 * Estados: OK, FALTA (necesario para operar) o PENDIENTE (recomendado, no bloquea).
 */
class PuestaEnMarcha
{
    /** Tarifas de seguro base (tasa sobre el valor declarado y prima mínima, Bs). */
    public const SEGURO_BASE = [
        'ELECTRONICO' => ['tasa' => 0.015, 'prima_minima' => 10],
        'FRAGIL' => ['tasa' => 0.02, 'prima_minima' => 10],
        'GENERAL' => ['tasa' => 0.01, 'prima_minima' => 5],
    ];

    /** Avisos automáticos al destinatario que necesitan plantilla aprobada por Meta. */
    public const PLANTILLAS = ['EN_CAMINO', 'ENTREGADO', 'INTENTO_FALLIDO', 'DIA_ENTREGA'];

    public const APLICABLES = ['reglas_excepcion', 'seguro'];

    public function items(): array
    {
        $sucursales = DB::table('branches')->where('activa', true)->get(['id', 'abreviatura', 'name']);
        $nSuc = $sucursales->count();
        $ids = $sucursales->pluck('id');
        $cuenta = fn ($q) => (int) $q->count();
        $conUbicacion = $cuenta(DB::table('branches')->where('activa', true)->whereNotNull('location'));
        $conZonas = $cuenta(DB::table('zona_reparto')->where('activa', true)->whereIn('sucursal_id', $ids)->distinct()->select('sucursal_id'));
        $conAlmacen = $cuenta(DB::table('almacen')->join('ubicacion_almacen', 'ubicacion_almacen.almacen_id', '=', 'almacen.id')
            ->where('almacen.activo', true)->whereIn('almacen.sucursal_id', $ids)->distinct()->select('almacen.sucursal_id'));
        $conSalida = $cuenta(DB::table('itinerario')->where('activo', true)->whereIn('sucursal_origen_id', $ids)->distinct()->select('sucursal_origen_id'));
        $servicios = DB::table('servicio')->where('activo', true)->get(['id', 'nombre', 'admite_seguro']);
        $conTarifa = $cuenta(DB::table('tarifario')->where('activo', true)->whereIn('servicio_id', $servicios->pluck('id'))
            ->where(fn ($q) => $q->whereExists(fn ($w) => $w->from('tarifa_rango')->whereColumn('tarifa_rango.tarifario_id', 'tarifario.id'))
                ->orWhereExists(fn ($w) => $w->from('tarifa_distancia')->whereColumn('tarifa_distancia.tarifario_id', 'tarifario.id')))
            ->distinct()->select('servicio_id'));
        $categoriasSeguro = DB::table('tarifa_seguro')->where('activa', true)->distinct()->pluck('categoria');
        $mensajeros = DB::table('users')->where('role', 'mensajero')->where('is_active', true)->pluck('id');
        $hoy = now()->setTimezone('America/La_Paz')->toDateString();
        $conVehiculo = $cuenta(DB::table('vehiculo_asignacion')->whereIn('user_id', $mensajeros)->where('desde', '<=', $hoy)
            ->where(fn ($q) => $q->whereNull('hasta')->orWhere('hasta', '>=', $hoy))->distinct()->select('user_id'));
        $roles = DB::table('users')->where('is_active', true)->whereIn('role', ['despachador', 'cajero', 'operador'])->distinct()->pluck('role');
        $plantillas = DB::table('plantilla_notificacion')->where('canal', 'WHATSAPP')->where('activa', true)->where('estado_meta', 'APROBADA')
            ->whereNotNull('plantilla_ext')->whereIn('evento', self::PLANTILLAS)->pluck('evento');
        $empresa = ParametrosEmpresa::todos()['datos'] ?? [];

        $item = fn (string $clave, string $titulo, bool $ok, bool $necesario, string $detalle, string $configurar, bool $auto = false) => [
            'clave' => $clave, 'titulo' => $titulo, 'estado' => $ok ? 'OK' : ($necesario ? 'FALTA' : 'PENDIENTE'),
            'detalle' => $detalle, 'configurar' => $configurar, 'se_puede_aplicar' => $auto && ! $ok,
        ];

        return [
            $item('empresa', 'Datos de la empresa (razón social y NIT)', ! empty($empresa['razon_social']) && ! empty($empresa['nit']), true,
                ! empty($empresa['nit']) ? 'NIT '.$empresa['nit'] : 'Sin razón social o NIT: hacen falta para facturar.', 'PATCH /admin/empresa'),
            $item('sucursales', 'Sucursales con su ubicación en el mapa', $nSuc > 0 && $conUbicacion === $nSuc, true,
                "{$conUbicacion} de {$nSuc} con ubicación (punto de salida de las rutas, mapa de la torre de control).", 'PATCH /admin/sucursales/{sucursal}'),
            $item('zonas', 'Zonas de reparto por sucursal', $nSuc > 0 && $conZonas === $nSuc, true,
                "{$conZonas} de {$nSuc} sucursales con zonas (cobertura, recargo de zona extendida, planificación de rutas).", 'POST /admin/zonas'),
            $item('almacenes', 'Almacén con ubicaciones (estantes) por sucursal', $nSuc > 0 && $conAlmacen === $nSuc, false,
                "{$conAlmacen} de {$nSuc} sucursales con almacén y ubicaciones (lecturas \"Ubicar\" e inventarios).", 'POST /admin/almacenes'),
            $item('servicios', 'Servicios activos', $servicios->isNotEmpty(), true, $servicios->count().' servicio(s) activo(s).', 'POST /admin/servicios'),
            $item('tarifas', 'Tarifa de cada servicio', $servicios->isNotEmpty() && $conTarifa === $servicios->count(), true,
                "{$conTarifa} de {$servicios->count()} servicios con tarifario cargado (sin tarifa no se cotiza ni se crea la guía).", 'POST /admin/tarifarios'),
            $item('seguro', 'Tarifas de seguro', ! $servicios->contains('admite_seguro', true) || $categoriasSeguro->count() >= 3, false,
                $categoriasSeguro->isEmpty() ? 'Sin tarifas de seguro: no se puede asegurar envíos.' : 'Categorías con tarifa: '.$categoriasSeguro->implode(', ').'.',
                'PUT /admin/tarifas-seguro/{categoria}', true),
            $item('red', 'Red de hubs y tramos (envíos entre ciudades)', $nSuc <= 1 || $conSalida === $nSuc, $nSuc > 1,
                $nSuc <= 1 ? 'Una sola sucursal: no hace falta.' : "{$conSalida} de {$nSuc} sucursales con al menos un tramo de salida.", 'POST /log/red/tramos'),
            $item('mensajeros', 'Mensajeros con vehículo asignado', $mensajeros->isNotEmpty() && $conVehiculo === $mensajeros->count(), false,
                "{$conVehiculo} de {$mensajeros->count()} mensajeros con vehículo (capacidad para optimizar rutas).", 'POST /admin/vehiculos/{vehiculo}/asignaciones'),
            $item('personal', 'Personal de operación (despachador, cajero, operador)', $roles->count() === 3, false,
                $roles->isEmpty() ? 'Solo el admin.' : 'Hay: '.$roles->implode(', ').'.', 'POST /admin/usuarios'),
            $item('reglas_excepcion', 'Reglas de excepción (alertas de la operación)', ReglaExcepcion::where('activa', true)->exists(), false,
                ReglaExcepcion::where('activa', true)->count().' regla(s) activa(s): sin reglas no hay alertas de faltantes, sin lectura ni riesgo de plazo.',
                'POST /admin/reglas-excepcion/predeterminadas', true),
            $item('plantillas', 'Plantillas de WhatsApp aprobadas por Meta', $plantillas->count() === count(self::PLANTILLAS), false,
                $plantillas->count().' de '.count(self::PLANTILLAS).' avisos al destinatario con plantilla aprobada'
                    .(($faltan = array_diff(self::PLANTILLAS, $plantillas->all())) ? '; faltan: '.implode(', ', $faltan).'.' : '.'),
                'PUT /admin/plantillas/{evento}'),
        ];
    }

    public function resumen(array $items): array
    {
        $c = collect($items);

        return ['listos' => $c->where('estado', 'OK')->count(), 'total' => $c->count(), 'faltan' => $c->where('estado', 'FALTA')->count(),
            'pendientes' => $c->where('estado', 'PENDIENTE')->count(), 'puede_operar' => $c->where('estado', 'FALTA')->isEmpty(),
            'porcentaje' => (int) round(100 * $c->where('estado', 'OK')->count() / max(1, $c->count()))];
    }

    /** Aplica los valores por defecto de lo que falta. @return array<string, int> creados por ítem */
    public function aplicar(array $claves): array
    {
        $r = [];
        if (in_array('reglas_excepcion', $claves, true)) {
            $r['reglas_excepcion'] = 0;
            foreach (ReglaExcepcionController::PREDETERMINADAS as $codigo => $regla) {
                $r['reglas_excepcion'] += (int) ReglaExcepcion::firstOrCreate(['codigo' => $codigo], $regla)->wasRecentlyCreated;
            }
        }
        if (in_array('seguro', $claves, true)) {
            $r['seguro'] = 0;
            foreach (self::SEGURO_BASE as $categoria => $t) {
                if (! TarifaSeguro::where('categoria', $categoria)->exists()) {
                    TarifaSeguro::create(['categoria' => $categoria] + $t);
                    $r['seguro']++;
                }
            }
        }

        return $r;
    }
}
