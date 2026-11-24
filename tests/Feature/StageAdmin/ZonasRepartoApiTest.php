<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Recargo;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;

/** Zonas de reparto: GeoJSON, asignación automática por trigger, recálculo, personal y recargo "zona extendida". */
class ZonasRepartoApiTest extends StageAdminTestCase
{
    /** Cuadrado [lng, lat] de lado `$lado` grados con esquina inferior izquierda en ($lng, $lat). */
    private function cuadrado(float $lng, float $lat, float $lado = 0.04): array
    {
        return ['type' => 'Polygon', 'coordinates' => [[
            [$lng, $lat], [$lng + $lado, $lat], [$lng + $lado, $lat + $lado], [$lng, $lat + $lado], [$lng, $lat],
        ]]];
    }

    public function test_zonas_asignacion_automatica_personal_y_recargo_zona_extendida(): void
    {
        $this->empresa('test-sa-zonas');
        $this->usuario('admin@sa-zon.test');
        $moto = $this->usuario('moto@sa-zon.test', 'mensajero');
        $ope = $this->usuario('ope@sa-zon.test', 'operador');

        [$sucursal, $cliente, $servicio, $vvi, $dirCentro] = $this->tenant->run(function () use ($ope) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $s = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            User::find($ope)->sucursales()->sync([$s->id]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            // Dirección cargada ANTES de que exista la zona: se reasigna al crearla.
            $dir = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $vvi->id, 'calle' => 'Centro', 'punto' => [-63.18, -17.78]]);

            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'LOCAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'Local', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'peso_desde' => 0, 'importe_base' => 20, 'importe_kg_adicional' => 0]);
            Recargo::create(['codigo' => 'ZEXT', 'nombre' => 'Zona extendida', 'tipo' => 'MONTO', 'valor' => 15, 'condicion' => ['zona_extendida' => true]]);

            return [$s->id, $cliente->id, $servicio->id, $vvi->id, $dir->id];
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-zon.test');
        $z = "{$this->base}/admin/zonas";

        // GeoJSON inválido: tipo, ilegible y "moño" que se cruza a sí mismo.
        $this->como($admin)->postJson($z, ['codigo' => 'X', 'nombre' => 'X', 'sucursal_id' => $sucursal, 'area' => ['type' => 'Point', 'coordinates' => [1, 2]]])
            ->assertUnprocessable()->assertJsonValidationErrors('area.type');
        $this->como($admin)->postJson($z, ['codigo' => 'X', 'nombre' => 'X', 'sucursal_id' => $sucursal, 'area' => ['type' => 'Polygon', 'coordinates' => [[[1, 2]]]]])
            ->assertUnprocessable()->assertJsonValidationErrors('area');
        $this->como($admin)->postJson($z, ['codigo' => 'X', 'nombre' => 'X', 'sucursal_id' => $sucursal, 'area' => ['type' => 'Polygon', 'coordinates' => [[
            [-63.2, -17.8], [-63.1, -17.7], [-63.1, -17.8], [-63.2, -17.7], [-63.2, -17.8],
        ]]]])->assertUnprocessable()->assertJsonValidationErrors('area');

        $centro = $this->como($admin)->postJson($z, ['codigo' => 'scz-c', 'nombre' => 'Centro', 'sucursal_id' => $sucursal, 'area' => $this->cuadrado(-63.20, -17.80)])
            ->assertCreated()->assertJsonPath('data.codigo', 'SCZ-C')
            ->assertJsonPath('data.reasignadas', 1)
            ->assertJsonPath('data.area.type', 'MultiPolygon')->assertJsonPath('data.direcciones', 1)
            ->json('data.id');
        $extendida = $this->como($admin)->postJson($z, ['codigo' => 'SCZ-EXT', 'nombre' => 'Periferia', 'sucursal_id' => $sucursal, 'es_extendida' => true,
            'area' => $this->cuadrado(-63.30, -17.90)])->assertCreated()->json('data.id');

        // Dirección nueva: el trigger le pone la zona.
        $zonaNueva = $this->tenant->run(fn () => Direccion::create(['cliente_id' => $cliente, 'ciudad_id' => $vvi, 'calle' => 'Lejos', 'punto' => [-63.28, -17.88]])->fresh()->zona_reparto_id);
        tenancy()->end();
        $this->assertSame($extendida, $zonaNueva);

        $this->como($admin)->getJson("{$z}/ubicar?lat=-17.78&lng=-63.18")->assertOk()->assertJsonPath('data.codigo', 'SCZ-C');
        $this->como($admin)->getJson("{$z}/ubicar?lat=-16.5&lng=-68.15")->assertOk()->assertJsonPath('data', null);

        // Zonas habituales del mensajero.
        $this->como($admin)->patchJson("{$this->base}/admin/personal/{$moto}", ['zona_ids' => [$centro, $extendida]])->assertOk()
            ->assertJsonCount(2, 'data.zonas');

        // Recargo "zona extendida": cobra solo si la entrega cae en la periferia.
        $tOpe = $this->token('ope@sa-zon.test');
        $envio = fn (float $lat, float $lng) => [
            'cliente_id' => $cliente, 'servicio_id' => $servicio, 'ciudad_destino_id' => $vvi, 'modalidad_pago' => 'PREPAGO', 'pieza' => ['peso_kg' => 1],
            'destinatario' => ['nombre' => 'D', 'celular' => '7', 'direccion' => 'x', 'lat' => $lat, 'lng' => $lng],
        ];
        $this->como($tOpe)->postJson("{$this->base}/mostrador/cotizar", $envio(-17.78, -63.18))->assertOk()->assertJsonPath('data.total', 20);
        $this->como($tOpe)->postJson("{$this->base}/mostrador/cotizar", $envio(-17.88, -63.28))->assertOk()->assertJsonPath('data.total', 35);
        $this->como($tOpe)->postJson("{$this->base}/mostrador/admisiones", $envio(-17.88, -63.28) + ['cobro' => ['medio' => 'EFECTIVO', 'recibido' => 50]])
            ->assertCreated()->assertJsonPath('data.guia.importe_total', 35);
        $this->como($admin)->getJson("{$this->base}/admin/recargos")->assertOk()->assertJsonPath('data.0.condicion_texto', 'Si la entrega es en zona extendida');

        // Desactivar la zona centro: su dirección queda sin zona.
        $this->como($admin)->patchJson("{$z}/{$centro}", ['activa' => false])->assertOk()->assertJsonPath('data.reasignadas', 1);
        $this->assertNull($this->tenant->run(fn () => Direccion::find($dirCentro)->zona_reparto_id));
        tenancy()->end();

        $this->como($admin)->getJson("{$z}?activa=1")->assertOk()->assertJsonCount(1, 'data');
    }
}
