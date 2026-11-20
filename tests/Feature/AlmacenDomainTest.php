<?php

namespace Tests\Feature;

use App\Models\Almacen;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Contenedor;
use App\Models\Guia;
use App\Models\Inventario;
use App\Models\Lectura;
use App\Models\Pieza;
use App\Models\UbicacionAlmacen;
use App\Models\ZonaAlmacen;
use Illuminate\Database\QueryException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Fase 4 del plan de migración a STAGE-CARGO: almacén y consolidación --
 * `almacen`/`zona_almacen`/`ubicacion_almacen`, `contenedor`+`contenedor_pieza`
 * (cierra los FK que `pieza` dejó diferidos en la fase 2), `inventario`+
 * `inventario_item` (con sus 2 funciones reales de Postgres), y `lectura`.
 */
class AlmacenDomainTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearGuiaConPieza(): array
    {
        $branch = Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);
        $pieza = Pieza::create(['guia_id' => $guia->id]);

        return [$branch, $pieza];
    }

    public function test_una_pieza_se_ubica_en_el_almacen_y_se_consolida_en_un_contenedor(): void
    {
        $tenant = $this->createTenant('test-almacen-pieza');
        tenancy()->initialize($tenant);

        [$branch, $pieza] = $this->crearGuiaConPieza();
        $almacen = Almacen::create(['sucursal_id' => $branch->id, 'nombre' => 'Bodega Central']);
        $zona = ZonaAlmacen::create(['almacen_id' => $almacen->id, 'codigo' => 'A', 'nombre' => 'Zona A']);
        $ubicacion = UbicacionAlmacen::create(['almacen_id' => $almacen->id, 'zona_id' => $zona->id, 'codigo' => 'A-01']);

        $pieza->update(['ubicacion_id' => $ubicacion->id, 'estado' => 'ALO']);
        $this->assertSame('A-01', $pieza->refresh()->ubicacion->codigo);

        $contenedor = Contenedor::create([
            'codigo' => 'VVI-S-0001', 'tipo' => 'SACA',
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
        ]);
        $contenedor->piezas()->attach($pieza->id);
        $pieza->update(['contenedor_id' => $contenedor->id]);

        $this->assertSame(1, $contenedor->piezas()->count());
        $this->assertSame($contenedor->id, $pieza->refresh()->contenedorActual->id);
    }

    public function test_abrir_inventario_carga_las_piezas_esperadas_y_leer_las_marca_ok_o_faltante(): void
    {
        $tenant = $this->createTenant('test-almacen-inventario');
        tenancy()->initialize($tenant);

        [$branch, $piezaEnUbicacion] = $this->crearGuiaConPieza();
        [, $piezaSinLeer] = $this->crearGuiaConPieza();
        $almacen = Almacen::create(['sucursal_id' => $branch->id, 'nombre' => 'Bodega Central']);
        $ubicacion = UbicacionAlmacen::create(['almacen_id' => $almacen->id, 'codigo' => 'A-01']);

        $piezaEnUbicacion->update(['ubicacion_id' => $ubicacion->id, 'estado' => 'ALO']);
        $piezaSinLeer->update(['ubicacion_id' => $ubicacion->id, 'estado' => 'ALO']);

        $inventario = Inventario::create(['almacen_id' => $almacen->id]);
        $this->assertSame(2, $inventario->abrir());

        $resultado = $inventario->leer($piezaEnUbicacion->codigo, $ubicacion->id);
        $this->assertSame('OK', $resultado);

        // La otra pieza nunca se lee -- queda FALTANTE en su propio item, no en la que sí se leyó.
        $itemFaltante = $inventario->items()->where('pieza_id', $piezaSinLeer->id)->first();
        $this->assertSame('FALTANTE', $itemFaltante->resultado);

        $sobrante = $inventario->leer('CODIGO-QUE-NO-EXISTE', $ubicacion->id);
        $this->assertSame('DESCONOCIDA', $sobrante);
    }

    public function test_lectura_exige_pieza_o_contenedor_salvo_resultado_desconocida(): void
    {
        $tenant = $this->createTenant('test-almacen-lectura');
        tenancy()->initialize($tenant);

        [$branch, $pieza] = $this->crearGuiaConPieza();
        $almacen = Almacen::create(['sucursal_id' => $branch->id, 'nombre' => 'Bodega Central']);

        $lectura = Lectura::create([
            'tipo' => 'LLEGADA', 'pieza_id' => $pieza->id, 'almacen_id' => $almacen->id,
            'codigo_leido' => $pieza->codigo, 'leido_en' => now(),
        ]);
        $this->assertNotNull($lectura->id); // uuid

        // Código leído que no corresponde a nada real -- DESCONOCIDA, sin pieza ni contenedor, está bien.
        Lectura::create(['tipo' => 'LLEGADA', 'codigo_leido' => 'NO-EXISTE', 'resultado' => 'DESCONOCIDA', 'leido_en' => now()]);

        // resultado=OK sin pieza ni contenedor -- viola el CHECK.
        $this->expectException(QueryException::class);
        Lectura::create(['tipo' => 'LLEGADA', 'codigo_leido' => 'X', 'leido_en' => now()]);
    }
}
