<?php

namespace Tests\Feature\StageBox;

use App\Models\BoxPaquete;
use App\Models\BoxTarifa;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Prealerta;
use App\Support\Box\Casilleros;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageBOX · tablero: en Miami, en tránsito, por cobrar, sin identificar y tipo de cambio del día. */
class TableroTest extends StageAdminTestCase
{
    public function test_indicadores_del_tablero(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-box-tablero');
        $this->usuario('box@ubb.test', 'operador_box');
        $this->usuario('caja@ubb.test', 'cajero');
        $f = $this->tenant->run(function () {
            $ciudad = fn ($c) => Ciudad::where('codigo', $c)->value('id');
            $wh = Branch::create(['abreviatura' => 'MIA', 'name' => 'Warehouse Miami', 'city' => 'Miami', 'ciudad_id' => $ciudad('MIA'), 'address' => 'Doral', 'tipo' => 'WAREHOUSE']);
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'ciudad_id' => $ciudad('VVI'), 'address' => 'x', 'tipo' => 'OFICINA']);
            BoxTarifa::create(['nombre' => 'Miami', 'modalidad' => 'AEREO_CARGA', 'usd_kg' => 30, 'predeterminada' => true]);
            DB::table('tipo_cambio')->insert(['fecha' => '2026-12-01', 'compra' => 6.86, 'venta' => 6.96]);
            $c = app(Casilleros::class)->abrir(Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ximena Paz', 'nro_documento' => '4455667',
                'celular' => '70011122', 'canal_alta' => 'ADMIN']), $scz->id);
            Prealerta::create(['casillero_id' => $c->id, 'tienda' => 'eBay', 'tracking' => 'PEND-1', 'contenido' => 'Libro', 'valor_usd' => 20]);

            return ['wh' => $wh->id, 'scz' => $scz->id, 'casillero' => $c->codigo];
        });
        tenancy()->end();
        $t = $this->token('box@ubb.test');
        $b = "{$this->base}/box";
        $recibir = fn ($tracking, $casillero = null) => $this->como($t)->post("{$b}/recepcion", array_filter(['sucursal_id' => $f['wh'], 'tracking' => $tracking,
            'casillero' => $casillero, 'peso_kg' => 2, 'foto_paquete' => UploadedFile::fake()->image('p.jpg'), 'foto_etiqueta' => UploadedFile::fake()->image('e.jpg')]),
            ['Accept' => 'application/json'])->assertCreated()->json('data');
        [$p1, $p2] = [$recibir('TRK-1', $f['casillero']), $recibir('TRK-2', $f['casillero'])];
        $recibir('TRK-3', $f['casillero']);
        $recibir('SIN-1');

        // Un embarque en tránsito con p1; p2 ya está en Bolivia, listo y sin pagar.
        $e = $this->como($t)->postJson("{$b}/embarques", ['sucursal_id' => $f['wh'], 'destino_id' => $f['scz'], 'modalidad' => 'EQUIPAJE', 'documento_transporte' => 'EQ-1'])->json('data.id');
        $this->como($t)->postJson("{$b}/embarques/{$e}/paquetes", ['codigo' => $p1['codigo']])->assertOk();
        $this->como($t)->postJson("{$b}/embarques/{$e}/avanzar")->assertOk();
        $this->como($t)->postJson("{$b}/embarques/{$e}/avanzar")->assertOk()->assertJsonPath('data.estado', 'EN_TRANSITO');
        $this->tenant->run(fn () => BoxPaquete::where('id', $p2['id'])->update(['estado' => 'LISTO']));
        tenancy()->end();

        $this->como($t)->getJson("{$b}/tablero")->assertOk()
            ->assertJsonPath('data.en_miami.paquetes', 1)->assertJsonPath('data.en_miami.hoy', 1)
            ->assertJsonPath('data.en_transito.embarques', 1)->assertJsonPath('data.en_transito.paquetes', 1)
            ->assertJsonPath('data.por_cobrar.paquetes', 1)->assertJsonPath('data.por_cobrar.usd', 60)->assertJsonPath('data.por_cobrar.bs', 417.6)
            ->assertJsonPath('data.sin_identificar.paquetes', 1)->assertJsonPath('data.sin_identificar.urgentes', 0)
            ->assertJsonPath('data.prealertas_pendientes', 1)->assertJsonPath('data.tipo_cambio_hoy', true);
        $this->como($t)->getJson("{$b}/tablero?sucursal_id={$f['wh']}")->assertOk()->assertJsonPath('data.en_miami.paquetes', 1);

        // Una semana después: el sin identificar es urgente, no llegó nada hoy y falta el cambio del día.
        $this->travel(8)->days();
        $t = $this->token('box@ubb.test');
        $this->como($t)->getJson("{$b}/tablero")->assertJsonPath('data.sin_identificar.urgentes', 1)->assertJsonPath('data.en_miami.hoy', 0)
            ->assertJsonPath('data.tipo_cambio_hoy', false)->assertJsonPath('data.por_cobrar.tipo_cambio', 6.96);

        $this->como($this->token('caja@ubb.test'))->getJson("{$b}/tablero")->assertForbidden()->assertJsonPath('permiso', 'box.tablero');
    }
}
