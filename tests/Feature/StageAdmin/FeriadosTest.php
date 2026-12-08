<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Feriado;
use App\Models\Servicio;
use App\Models\VentanaRecojo;
use App\Support\Calendario\Calendario;
use App\Support\Calendario\FeriadosBolivia;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Feriados: los de Bolivia de un año (Pascua, traslado al lunes), el CRUD de StageADMIN y los
 * cálculos de días hábiles que los respetan (fecha estimada, recojos programados).
 */
class FeriadosTest extends StageAdminTestCase
{
    public function test_feriados_de_bolivia_de_un_anio(): void
    {
        $this->assertSame('2026-04-05', FeriadosBolivia::pascua(2026)->toDateString());
        $this->assertSame('2027-03-28', FeriadosBolivia::pascua(2027)->toDateString());

        $f = collect(FeriadosBolivia::delAnio(2026))->keyBy(fn ($x) => $x['nombre'].'|'.($x['departamento'] ?? ''));
        $this->assertSame('2026-02-16', $f['Carnaval (lunes)|']['fecha']);
        $this->assertSame('2026-02-17', $f['Carnaval (martes)|']['fecha']);
        $this->assertSame('2026-04-03', $f['Viernes Santo|']['fecha']);
        $this->assertSame('2026-06-04', $f['Corpus Christi|']['fecha']);
        // 21 de junio de 2026 es domingo: se pasa al lunes.
        $this->assertSame('2026-06-22', $f['Año Nuevo Andino Amazónico (se pasa al lunes)|']['fecha']);
        $this->assertSame('2026-09-24', $f['Aniversario de Santa Cruz|Santa Cruz']['fecha']);
        $this->assertCount(20, $f);
    }

    public function test_crud_e_importacion_desde_stageadmin(): void
    {
        $this->empresa('test-feriados-crud');
        $this->usuario('admin@fer.test');
        $this->usuario('caja@fer.test', 'cajero');
        $admin = $this->token('admin@fer.test');
        $url = "{$this->base}/admin/feriados";

        $this->como($this->token('caja@fer.test'))->getJson($url)->assertForbidden();

        $this->como($admin)->postJson("{$url}/importar", ['anio' => 2026])->assertCreated()
            ->assertJsonPath('data.agregados', 20)->assertJsonPath('data.ya_estaban', 0);
        // Importar de nuevo no duplica.
        $this->como($admin)->postJson("{$url}/importar", ['anio' => 2026])->assertCreated()
            ->assertJsonPath('data.agregados', 0)->assertJsonPath('data.ya_estaban', 20);

        $this->como($admin)->getJson("{$url}?anio=2026")->assertOk()->assertJsonCount(20, 'data')
            ->assertJsonPath('data.0.fecha', '2026-01-01')->assertJsonPath('data.0.importado', true);
        // Santa Cruz: los 11 nacionales y el suyo.
        $this->como($admin)->getJson("{$url}?anio=2026&departamento=Santa Cruz")->assertOk()->assertJsonCount(12, 'data');

        // Uno propio de la empresa (nacional); repetido en el mismo día y alcance: no.
        $id = $this->como($admin)->postJson($url, ['fecha' => '2026-12-24', 'nombre' => 'Nochebuena (media jornada)'])
            ->assertCreated()->assertJsonPath('data.departamento', null)->assertJsonPath('data.importado', false)->json('data.id');
        $this->como($admin)->postJson($url, ['fecha' => '2026-12-24', 'nombre' => 'Otro'])->assertUnprocessable()->assertJsonValidationErrors('fecha');
        // El mismo día pero de un departamento: sí.
        $this->como($admin)->postJson($url, ['fecha' => '2026-12-24', 'nombre' => 'Local', 'departamento' => 'Beni'])->assertCreated();
        $this->como($admin)->postJson($url, ['fecha' => '2026-12-26', 'nombre' => 'X', 'departamento' => 'Narnia'])->assertUnprocessable()
            ->assertJsonValidationErrors('departamento');

        $this->como($admin)->patchJson("{$url}/{$id}", ['nombre' => 'Nochebuena'])->assertOk()->assertJsonPath('data.nombre', 'Nochebuena');
        $this->como($admin)->deleteJson("{$url}/{$id}")->assertOk();
        $this->assertSame(21, $this->tenant->run(fn () => Feriado::count()));
    }

    public function test_dias_habiles_fecha_estimada_y_recojos_programados(): void
    {
        $this->empresa('test-feriados-calendario');
        $this->tenant->run(function () {
            foreach (FeriadosBolivia::delAnio(2026) as $f) {
                Feriado::create([...$f, 'importado' => true]);
            }
            $scz = Ciudad::where('codigo', 'VVI')->value('id');
            $lpz = Ciudad::where('codigo', 'LPB')->value('id');
            $cal = new Calendario;

            // El aniversario de Santa Cruz no es hábil en Santa Cruz, sí en La Paz.
            $this->assertFalse($cal->esHabil('2026-09-24', $scz));
            $this->assertTrue($cal->esHabil('2026-09-24', $lpz));
            $this->assertFalse($cal->esHabil('2026-09-27', $lpz)); // domingo

            // Viernes 19/06 a las 9:00 + 48 h = domingo 21 → lunes 22 es feriado nacional → martes 23.
            $this->travelTo(Carbon::parse('2026-06-19 09:00', Calendario::ZONA));
            $this->assertSame('2026-06-23', $cal->fechaEstimada(new Servicio(['horas_compromiso' => 48]), $scz));
            $this->travelBack();

            // Recojos programados: no se arman en un feriado de la ciudad de la dirección.
            Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x', 'ciudad_id' => $scz]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);
            $dir = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $scz, 'calle' => 'x', 'punto' => [-63.18, -17.78]]);
            VentanaRecojo::create(['cliente_id' => $cliente->id, 'direccion_id' => $dir->id, 'tipo' => 'FIJO', 'vigente_desde' => '2026-01-01',
                'dias_semana' => [1, 2, 3, 4, 5], 'hora_desde' => '09:00', 'hora_hasta' => '12:00']);
            $generar = fn (string $dia) => (int) DB::selectOne('select fn_generar_recojos_programados(?::date) as n', [$dia])->n;
            $this->assertSame(0, $generar('2026-09-24')); // jueves, aniversario de Santa Cruz
            $this->assertSame(1, $generar('2026-09-25')); // viernes hábil
        });
        tenancy()->end();
    }
}
