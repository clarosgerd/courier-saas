<?php

namespace Tests\Feature\Empresa;

use App\Actions\CrearEmpresaAction;
use App\Livewire\Empresa\Servicios\Index as ServiciosIndex;
use App\Livewire\Empresa\Tarifarios\Editor;
use App\Livewire\Empresa\Tarifarios\Index as TarifariosIndex;
use App\Models\Ciudad;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Publico\CotizacionPublicaResolver;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** StageADMIN · ADM-07 Servicios y ADM-08 Tarifarios, en el panel de la empresa. */
class ServiciosTarifariosTest extends TestCase
{
    use CreatesTenants;

    private const HOST = 'http://test-panel-tarifas.courier-saas.test';

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createdTenantIds[] = 'test-panel-tarifas';
        $resultado = (new CrearEmpresaAction)->handle([
            'name' => 'Courier Tarifas', 'slug' => 'test-panel-tarifas',
            'admin_nombre' => 'Ana Tarifas', 'admin_email' => 'ana@tarifas.test',
        ]);
        $this->tenant = $resultado['tenant'];
        tenancy()->initialize($this->tenant);
        $this->admin = User::where('email', 'ana@tarifas.test')->firstOrFail();
        $this->admin->update(['debe_cambiar_password' => false]);
        $this->actingAs($this->admin, 'web');
    }

    protected function tearDown(): void
    {
        Auth::guard('web')->logout();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function ciudad(string $codigo): int
    {
        return Ciudad::where('codigo', $codigo)->value('id');
    }

    public function test_las_pantallas_cargan_con_el_menu_y_respetan_el_cambio_de_password(): void
    {
        $tarifario = Tarifario::create(['nombre' => 'T', 'servicio_id' => Servicio::create(['codigo' => 'X', 'nombre' => 'X', 'ambito' => 'LOCAL'])->id, 'metodo' => 'MATRIZ']);
        tenancy()->end();

        foreach (['/panel/servicios' => 'Nuevo servicio', '/panel/tarifarios' => 'Nuevo tarifario', "/panel/tarifarios/{$tarifario->id}" => 'Simulador'] as $ruta => $texto) {
            $this->get(self::HOST.$ruta)->assertOk()->assertSee($texto)->assertSee('Tarifarios')->assertSee('Courier Tarifas');
        }

        tenancy()->initialize($this->tenant);
        $this->admin->update(['debe_cambiar_password' => true]);
        tenancy()->end();
        $this->get(self::HOST.'/panel/tarifarios')->assertRedirect(self::HOST.'/password');
    }

    public function test_crea_edita_y_desactiva_un_servicio_con_auditoria(): void
    {
        Livewire::test(ServiciosIndex::class)
            ->call('nuevo')
            ->set('form.codigo', 'exp')
            ->set('form.nombre', 'Express')
            ->set('form.horas_compromiso', '24')
            ->call('guardar')
            ->assertHasNoErrors()
            ->assertSet('editandoId', null)
            ->assertSee('Express');

        $servicio = Servicio::where('codigo', 'EXP')->firstOrFail();
        $this->assertSame(24, $servicio->horas_compromiso);
        $this->assertTrue($servicio->visible_cliente);

        // Código duplicado o con caracteres inválidos.
        Livewire::test(ServiciosIndex::class)
            ->call('nuevo')->set('form.codigo', 'EXP')->set('form.nombre', 'Otro')->call('guardar')
            ->assertHasErrors(['form.codigo' => 'unique'])
            ->set('form.codigo', 'MAL ESP')->call('guardar')
            ->assertHasErrors(['form.codigo' => 'regex']);

        Livewire::test(ServiciosIndex::class)
            ->call('editar', $servicio->id)
            ->set('form.nombre', 'Express 24h')
            ->set('form.visible_cliente', false)
            ->call('guardar')
            ->assertHasNoErrors()
            ->call('alternarActivo', $servicio->id)
            ->call('editar', $servicio->id)
            ->assertSee('Último cambio por')
            ->assertSee('Ana Tarifas');

        $servicio->refresh();
        $this->assertSame('Express 24h', $servicio->nombre);
        $this->assertFalse($servicio->visible_cliente);
        $this->assertFalse($servicio->activo);
        $this->assertEquals($this->admin->id, Activity::forSubject($servicio)->latest('id')->first()->causer_id);
    }

    public function test_matriz_valida_rangos_copia_y_el_cotizador_publico_usa_los_precios(): void
    {
        $servicio = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL']);
        [$scz, $lpz] = [$this->ciudad('VVI'), $this->ciudad('LPB')];

        $alta = Livewire::test(TarifariosIndex::class)
            ->call('nuevo')
            ->set('form.nombre', 'General')
            ->set('form.servicio_id', $servicio->id)
            ->call('guardar')
            ->assertHasNoErrors();
        $tarifario = Tarifario::where('nombre', 'General')->firstOrFail();
        $alta->assertRedirect(route('empresa.tarifarios.editor', $tarifario));
        $this->assertSame($this->admin->id, $tarifario->created_by);

        $editor = Livewire::test(Editor::class, ['tarifario' => $tarifario])
            ->call('seleccionarCelda', $scz, $lpz)
            ->set('filas', [
                ['desde' => 0, 'hasta' => 5, 'base' => 35, 'adicional' => 0],
                ['desde' => 3, 'hasta' => '', 'base' => 35, 'adicional' => 8],
            ])
            ->call('guardarCelda')
            ->assertHasErrors('filas');
        $this->assertSame(0, TarifaRango::count());

        $editor->set('filas', [
            ['desde' => 0, 'hasta' => 1, 'base' => 35, 'adicional' => 0],
            ['desde' => 1, 'hasta' => '', 'base' => 35, 'adicional' => 8],
        ])->call('guardarCelda')->assertHasNoErrors()->assertSee('Guardado');
        $this->assertSame(2, TarifaRango::where('ciudad_origen_id', $scz)->where('ciudad_destino_id', $lpz)->count());

        // Simulador: 1 kg cae en el rango "hasta 1" (frontera), 3 kg = 35 + 2 × 8.
        $editor->set('simOrigenId', $scz)->set('simDestinoId', $lpz)->set('simPeso', '1')->call('simular')
            ->assertSet('simResultado.precio', 35.0)
            ->set('simPeso', '3')->call('simular')
            ->assertSet('simResultado.precio', 51.0);

        // Copiar a la inversa, y después a todas las vacías (no pisa las que ya tienen precio).
        $editor->call('copiarA', 'inversa');
        $this->assertSame(2, TarifaRango::where('ciudad_origen_id', $lpz)->where('ciudad_destino_id', $scz)->count());
        $editor->call('seleccionarCelda', $lpz, $scz)
            ->set('filas.1.adicional', 9)->call('guardarCelda')
            ->call('seleccionarCelda', $scz, $lpz)->call('copiarA', 'vacias');
        $ciudades = Ciudad::where('activo', true)->count();
        $this->assertSame($ciudades * $ciudades * 2, TarifaRango::count());
        $this->assertEquals(9, TarifaRango::where('ciudad_origen_id', $lpz)->where('ciudad_destino_id', $scz)->where('peso_desde', 1)->value('importe_kg_adicional'));

        // Lo cargado en el panel es lo que cotiza el sitio público.
        $cotizacion = (new CotizacionPublicaResolver)->cotizar([
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Cochabamba', 'servicio_id' => $servicio->id, 'weight_kg' => 2,
        ]);
        $this->assertSame(43.0, $cotizacion['price']);
        $this->assertTrue(Activity::forSubject($tarifario)->where('event', 'precios')->exists());
    }

    public function test_el_metodo_no_cambia_con_precios_cargados_y_distancia_guarda_tramos(): void
    {
        $servicio = Servicio::create(['codigo' => 'LOC', 'nombre' => 'Local', 'ambito' => 'LOCAL']);
        $tarifario = Tarifario::create(['nombre' => 'Por km', 'servicio_id' => $servicio->id, 'metodo' => 'DISTANCIA'])->fresh();

        Livewire::test(Editor::class, ['tarifario' => $tarifario])
            ->set('filas', [
                ['desde' => 0, 'hasta' => 10, 'base' => 10, 'por_km' => 1, 'por_kg' => 0.5, 'peso_minimo' => 1],
                ['desde' => 10, 'hasta' => '', 'base' => 15, 'por_km' => 0.8, 'por_kg' => 0.5, 'peso_minimo' => 1],
            ])
            ->call('guardarTramos')
            ->assertHasNoErrors()
            ->set('simKm', '20')->set('simPeso', '4')->call('simular')
            // 15 + 20 × 0.8 + 4 × 0.5
            ->assertSet('simResultado.precio', 33.0)
            ->call('editarCabecera')
            ->set('form.metodo', 'MATRIZ')
            ->set('form.nombre', 'Por km 2027')
            ->call('guardarCabecera')
            ->assertHasNoErrors();

        $tarifario->refresh();
        $this->assertSame('DISTANCIA', $tarifario->metodo);
        $this->assertSame('Por km 2027', $tarifario->nombre);
        $this->assertSame(2, $tarifario->distancias()->count());
    }
}
