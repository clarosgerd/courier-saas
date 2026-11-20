<?php

namespace Tests\Feature;

use App\Models\AjusteGuia;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Custodia;
use App\Models\Excepcion;
use App\Models\Guia;
use App\Models\Reclamo;
use App\Models\ReclamoDocumento;
use App\Models\ReglaExcepcion;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Fase 9 del plan de migración a STAGE-CARGO: control y posventa --
 * `regla_excepcion`+`excepcion`, `reclamo`+`reclamo_documento`,
 * `ajuste_guia`, `custodia`. Sin funciones nuevas de Postgres (a diferencia
 * de la mayoría de las fases anteriores) -- toda la lógica de negocio acá
 * son CHECK constraints e índices únicos parciales.
 */
class ExcepcionControlDomainTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearGuia(): array
    {
        $branch = Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);

        return [$branch, $cliente, $guia];
    }

    public function test_excepcion_se_detecta_contra_una_guia_y_abre_en_estado_abierta(): void
    {
        $tenant = $this->createTenant('test-excepcion-abierta');
        tenancy()->initialize($tenant);

        [, , $guia] = $this->crearGuia();
        $regla = ReglaExcepcion::create(['codigo' => 'SLA24', 'tipo' => 'SIN_LECTURA', 'descripcion' => 'Sin lectura 24h', 'severidad' => 'ALTA']);
        $excepcion = Excepcion::create(['regla_id' => $regla->id, 'tipo' => 'SIN_LECTURA', 'severidad' => 'ALTA', 'guia_id' => $guia->id, 'detalle' => 'sin lectura hace 26h']);

        $this->assertSame('ABIERTA', $excepcion->estado);
        $this->assertSame($regla->id, $excepcion->regla->id);
    }

    public function test_dos_excepciones_abiertas_del_mismo_tipo_sobre_la_misma_pieza_se_rechazan(): void
    {
        $tenant = $this->createTenant('test-excepcion-duplicada');
        tenancy()->initialize($tenant);

        [, , $guia] = $this->crearGuia();
        $pieza = $guia->piezas()->create(['nro_pieza' => 1, 'codigo' => $guia->numero.'-1']);

        Excepcion::create(['tipo' => 'DANO', 'severidad' => 'MEDIA', 'pieza_id' => $pieza->id]);

        $this->expectException(UniqueConstraintViolationException::class);
        Excepcion::create(['tipo' => 'DANO', 'severidad' => 'MEDIA', 'pieza_id' => $pieza->id]);
    }

    public function test_una_excepcion_cerrada_no_bloquea_abrir_otra_del_mismo_tipo(): void
    {
        $tenant = $this->createTenant('test-excepcion-cerrada');
        tenancy()->initialize($tenant);

        [, , $guia] = $this->crearGuia();
        $pieza = $guia->piezas()->create(['nro_pieza' => 1, 'codigo' => $guia->numero.'-1']);

        $primera = Excepcion::create(['tipo' => 'DANO', 'severidad' => 'MEDIA', 'pieza_id' => $pieza->id]);
        $primera->update(['estado' => 'CERRADA', 'resolucion' => 'FALSA_ALARMA', 'cerrada_en' => now()]);

        $segunda = Excepcion::create(['tipo' => 'DANO', 'severidad' => 'MEDIA', 'pieza_id' => $pieza->id]);

        $this->assertSame('ABIERTA', $segunda->estado);
    }

    public function test_reclamo_se_asocia_a_su_excepcion_y_admite_documentos(): void
    {
        $tenant = $this->createTenant('test-reclamo-documentos');
        tenancy()->initialize($tenant);

        [, $cliente, $guia] = $this->crearGuia();
        $excepcion = Excepcion::create(['tipo' => 'RIESGO_SLA', 'severidad' => 'ALTA', 'guia_id' => $guia->id]);
        $reclamo = Reclamo::create([
            'numero' => 1, 'guia_id' => $guia->id, 'cliente_id' => $cliente->id, 'tipo' => 'DEMORA',
            'descripcion' => 'llegó 3 días tarde', 'plazo_respuesta' => now()->addDays(5), 'excepcion_id' => $excepcion->id,
        ]);
        $doc = ReclamoDocumento::create(['reclamo_id' => $reclamo->id, 'tipo' => 'MENSAJE', 'texto' => 'disculpas', 'autor_tipo' => 'EMPRESA']);

        $this->assertSame('RECIBIDO', $reclamo->estado);
        $this->assertSame($reclamo->id, $doc->reclamo->id);
        $this->assertSame($excepcion->id, $reclamo->excepcion->id);
    }

    public function test_reclamo_no_admite_monto_aprobado_por_encima_del_tope_asegurado(): void
    {
        $tenant = $this->createTenant('test-reclamo-tope');
        tenancy()->initialize($tenant);

        [, $cliente, $guia] = $this->crearGuia();

        $this->expectException(QueryException::class);
        Reclamo::create([
            'numero' => 1, 'guia_id' => $guia->id, 'cliente_id' => $cliente->id, 'tipo' => 'PERDIDA',
            'descripcion' => 'se perdió', 'plazo_respuesta' => now()->addDays(5),
            'monto_aprobado' => 500, 'tope_asegurado' => 300,
        ]);
    }

    public function test_ajuste_de_guia_registra_valor_anterior_y_nuevo(): void
    {
        $tenant = $this->createTenant('test-ajuste-guia');
        tenancy()->initialize($tenant);

        [, , $guia] = $this->crearGuia();
        $ajuste = AjusteGuia::create([
            'guia_id' => $guia->id, 'tipo' => 'PESO',
            'valor_anterior' => ['peso_kg' => 2.3], 'valor_nuevo' => ['peso_kg' => 3.1],
            'diferencia_importe' => 15.5,
        ]);

        $this->assertSame('REGISTRADO', $ajuste->estado);
        $this->assertSame(2.3, $ajuste->valor_anterior['peso_kg']);
    }

    public function test_una_guia_solo_puede_tener_una_custodia_vigente_a_la_vez(): void
    {
        $tenant = $this->createTenant('test-custodia-vigente');
        tenancy()->initialize($tenant);

        [$branch, , $guia] = $this->crearGuia();
        Custodia::create(['guia_id' => $guia->id, 'sucursal_id' => $branch->id, 'motivo' => 'NO_RECLAMADO', 'vence_en' => now()->addDays(5)]);

        $this->expectException(UniqueConstraintViolationException::class);
        Custodia::create(['guia_id' => $guia->id, 'sucursal_id' => $branch->id, 'motivo' => 'RETENIDO', 'vence_en' => now()->addDays(3)]);
    }

    public function test_cerrar_una_custodia_permite_abrir_otra_sobre_la_misma_guia(): void
    {
        $tenant = $this->createTenant('test-custodia-cerrada');
        tenancy()->initialize($tenant);

        [$branch, , $guia] = $this->crearGuia();
        $primera = Custodia::create(['guia_id' => $guia->id, 'sucursal_id' => $branch->id, 'motivo' => 'NO_RECLAMADO', 'vence_en' => now()->addDays(5)]);
        $primera->update(['estado' => 'DEVUELTA', 'cerrada_en' => now()]);

        $segunda = Custodia::create(['guia_id' => $guia->id, 'sucursal_id' => $branch->id, 'motivo' => 'RETIRO_SUCURSAL', 'vence_en' => now()->addDays(3)]);

        $this->assertSame('VIGENTE', $segunda->estado);
    }
}
