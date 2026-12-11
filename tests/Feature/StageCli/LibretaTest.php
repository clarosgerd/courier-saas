<?php

namespace Tests\Feature\StageCli;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\VentanaRecojo;
use App\Models\ZonaReparto;
use App\Support\Cli\CodigoAcceso;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** StageCLI · CLI-14 Libreta (direcciones y destinatarios) y catálogos. */
class LibretaTest extends StageCliTestCase
{
    private int $vvi;

    private int $zona;

    private function preparar(string $empresa): void
    {
        $this->empresa($empresa);
        [$this->vvi, $this->zona] = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $s = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'Av. Cañoto 123']);
            $s->horarios()->create(['dia_semana' => 1, 'hora_desde' => '08:00', 'hora_hasta' => '18:00']);
            $zona = ZonaReparto::create(['sucursal_id' => $s->id, 'codigo' => 'Z07', 'nombre' => 'Equipetrol', 'es_extendida' => true,
                'area' => DB::raw("ST_Multi(ST_GeomFromText('POLYGON((-63.20 -17.80, -63.10 -17.80, -63.10 -17.70, -63.20 -17.70, -63.20 -17.80))', 4326))::geography")]);

            return [$vvi->id, $zona->id];
        });
        tenancy()->end();
    }

    private function direccion(array $extra = []): array
    {
        return $extra + ['alias' => 'Casa', 'ciudad_id' => $this->vvi, 'calle' => 'Calle Los Pinos', 'numero' => '245', 'referencia' => 'Puerta verde',
            'lat' => -17.75, 'lng' => -63.15];
    }

    public function test_mis_direcciones_con_zona_predeterminada_ventanas_y_adjuntos(): void
    {
        Storage::fake('local');
        $this->preparar('test-cli-libreta');
        $t = $this->registrarPersona();
        $d = "{$this->base}/cli/direcciones";

        $this->como($t)->postJson($d, ['calle' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['ciudad_id', 'lat', 'lng']);
        $this->como($t)->postJson($d, $this->direccion(['horario_recepcion' => [['dias' => [1, 2], 'desde' => '12:00', 'hasta' => '09:00']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('horario_recepcion.0.hasta');

        // La primera queda predeterminada; la zona la detecta el punto.
        $casa = $this->como($t)->postJson($d, $this->direccion(['horario_recepcion' => [['dias' => [5, 1, 2], 'desde' => '09:00', 'hasta' => '12:00']]]))
            ->assertCreated()->assertJsonPath('data.predeterminada', true)->assertJsonPath('data.sirve_recojo', true)
            ->assertJsonPath('data.zona.codigo', 'Z07')->assertJsonPath('data.zona.es_extendida', true)
            ->assertJsonPath('data.horario_recepcion.0.dias', [1, 2, 5])->assertJsonPath('data.lat', -17.75)->json('data.id');
        // Fuera de la zona: sin cobertura. Marcarla predeterminada desmarca la otra.
        $oficina = $this->como($t)->postJson($d, $this->direccion(['alias' => 'Oficina', 'lat' => -16.5, 'lng' => -68.1, 'predeterminada' => true, 'sirve_recojo' => false]))
            ->assertCreated()->assertJsonPath('data.zona', null)->json('data.id');
        $this->como($t)->getJson($d)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $oficina)->assertJsonPath('data.1.predeterminada', false);
        $this->como($t)->getJson("{$d}?recojo=1")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $casa);

        // Ventanas de recojo del courier: en solo lectura.
        $this->tenant->run(fn () => VentanaRecojo::create(['cliente_id' => Direccion::find($casa)->cliente_id, 'direccion_id' => $casa, 'tipo' => 'FIJO',
            'dias_semana' => [1, 3, 5], 'hora_desde' => '16:00', 'hora_hasta' => '17:00']));
        tenancy()->end();
        $this->como($t)->getJson("{$d}?recojo=1")->assertJsonPath('data.0.ventanas_recojo.0.dias_semana', [1, 3, 5])
            ->assertJsonPath('data.0.ventanas_recojo.0.hora_desde', '16:00');

        // Foto de fachada y nota de voz.
        $this->como($t)->postJson("{$d}/{$casa}/adjuntos", [])->assertUnprocessable();
        $this->como($t)->post("{$d}/{$casa}/adjuntos", [
            'foto' => UploadedFile::fake()->image('fachada.jpg'),
            'audio' => UploadedFile::fake()->create('indicaciones.mp3', 100, 'audio/mpeg'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.tiene_foto', true)->assertJsonPath('data.tiene_audio', true);
        $this->como($t)->get("{$d}/{$casa}/foto")->assertOk();
        $this->como($t)->get("{$d}/{$oficina}/audio")->assertNotFound();

        // Editar y eliminar: al borrar la predeterminada, pasa a serlo otra.
        $this->como($t)->patchJson("{$d}/{$casa}", ['referencia' => 'Portón negro', 'lat' => -16.5, 'lng' => -68.1])->assertOk()
            ->assertJsonPath('data.referencia', 'Portón negro')->assertJsonPath('data.zona', null);
        $this->como($t)->deleteJson("{$d}/{$oficina}")->assertOk();
        $this->como($t)->getJson($d)->assertJsonCount(1, 'data')->assertJsonPath('data.0.predeterminada', true);

        // Otro cliente no ve ni toca la libreta ajena.
        $this->travel(CodigoAcceso::REENVIO_SEG + 1)->seconds();
        $otro = $this->registrarPersona('7777777', '70000001');
        $this->como($otro)->getJson($d)->assertOk()->assertJsonCount(0, 'data');
        $this->como($otro)->patchJson("{$d}/{$casa}", ['alias' => 'Mía'])->assertNotFound();
        $this->como($otro)->get("{$d}/{$casa}/foto")->assertNotFound();
    }

    public function test_destinatarios_con_direcciones_y_registro_con_direccion_de_recojo(): void
    {
        $this->preparar('test-cli-destinatarios');
        // El registro puede traer la dirección de recojo: queda predeterminada.
        $t = $this->registrarPersona('6543210', '71234567', ['direccion' => $this->direccion(['alias' => 'Almacén'])]);
        $this->como($t)->getJson("{$this->base}/cli/direcciones")->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.alias', 'Almacén')->assertJsonPath('data.0.predeterminada', true);

        $r = "{$this->base}/cli/destinatarios";
        $this->como($t)->postJson($r, ['nombre' => 'Ana', 'celular' => '71', 'direcciones' => [['calle' => 'x']]])->assertUnprocessable()
            ->assertJsonValidationErrors(['celular', 'direcciones.0.ciudad_id', 'direcciones.0.referencia']);

        $ana = $this->como($t)->postJson($r, ['nombre' => 'Ana Flores', 'celular' => '+591 76543298', 'tipo_documento_codigo' => 'CI', 'nro_documento' => '7845123',
            'direcciones' => [$this->direccion(['alias' => 'Trabajo'])]])->assertCreated()
            ->assertJsonPath('data.direcciones_count', 1)->assertJsonPath('data.direcciones.0.sirve_recojo', false)
            ->assertJsonPath('data.direcciones.0.predeterminada', true)->assertJsonPath('data.documento.numero', '7845123')->json('data.id');
        $this->como($t)->postJson("{$r}/{$ana}/direcciones", $this->direccion(['alias' => 'Casa', 'referencia' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('referencia');
        $this->como($t)->postJson("{$r}/{$ana}/direcciones", $this->direccion(['alias' => 'Casa', 'sirve_recojo' => true]))->assertCreated()
            ->assertJsonPath('data.predeterminada', false)->assertJsonPath('data.sirve_recojo', false);
        $this->como($t)->postJson($r, ['nombre' => 'Pedro Mamani', 'celular' => '70011223', 'empresa' => 'Kantuta'])->assertCreated();

        // Las direcciones de destinatarios no se mezclan con las propias.
        $this->como($t)->getJson("{$this->base}/cli/direcciones")->assertJsonCount(1, 'data');
        $this->como($t)->getJson($r)->assertOk()->assertJsonCount(2, 'data');
        $this->como($t)->getJson("{$r}?q=kant")->assertJsonCount(1, 'data')->assertJsonPath('data.0.nombre', 'Pedro Mamani');
        $this->como($t)->getJson("{$r}?q=7654")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ana);
        $this->como($t)->getJson("{$r}/{$ana}")->assertOk()->assertJsonCount(2, 'data.direcciones')->assertJsonPath('data.ultimo_envio', null);

        $this->como($t)->patchJson("{$r}/{$ana}", ['empresa' => 'Tienda Kantuta'])->assertOk()->assertJsonPath('data.empresa', 'Tienda Kantuta');
        $this->como($t)->deleteJson("{$r}/{$ana}")->assertOk();
        $this->como($t)->getJson("{$r}/{$ana}")->assertNotFound();
        $this->tenant->run(fn () => $this->assertSame(1, Direccion::count())); // solo queda la propia
        tenancy()->end();
    }

    public function test_catalogos_y_ubicar_tambien_con_la_cuenta_pendiente(): void
    {
        $this->preparar('test-cli-catalogos');
        $t = $this->registrarPersona();
        $this->tenant->run(function () {
            Cliente::query()->update(['estado' => 'PENDIENTE']);
            // Un warehouse del exterior (StageBOX) no es una sucursal donde el cliente lleve o retire algo.
            Branch::create(['abreviatura' => 'MIA', 'name' => 'Warehouse Miami', 'city' => 'Miami', 'ciudad_id' => Ciudad::where('codigo', 'MIA')->value('id'),
                'address' => 'Doral, FL', 'tipo' => 'WAREHOUSE']);
        });
        tenancy()->end();

        $this->como($t)->getJson("{$this->base}/cli/catalogos")->assertOk()->assertJsonCount(1, 'data.sucursales')
            ->assertJsonPath('data.sucursales.0.abreviatura', 'SCZ')->assertJsonPath('data.sucursales.0.horarios.0.desde', '08:00')
            ->assertJsonStructure(['data' => ['ciudades', 'sucursales', 'tipos_embalaje', 'tipos_documento', 'servicios', 'seguros']]);
        $this->como($t)->getJson("{$this->base}/cli/zonas/ubicar?lat=-17.75&lng=-63.15")->assertOk()
            ->assertJsonPath('data.cobertura', true)->assertJsonPath('data.zona.nombre', 'Equipetrol');
        $this->como($t)->getJson("{$this->base}/cli/zonas/ubicar?lat=-16.5&lng=-68.1")->assertOk()->assertJsonPath('data.cobertura', false);
        // La libreta, recién con la cuenta activa.
        $this->como($t)->getJson("{$this->base}/cli/direcciones")->assertForbidden()->assertJsonPath('codigo', 'CLIENTE_NO_ACTIVO');
    }
}
