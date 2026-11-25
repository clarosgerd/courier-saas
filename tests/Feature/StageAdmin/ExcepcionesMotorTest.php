<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Mail\ExcepcionesDetectadas;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Excepcion;
use App\Models\Guia;
use App\Models\Lectura;
use App\Models\Manifiesto;
use App\Models\ManifiestoItem;
use App\Models\Reclamo;
use App\Models\Servicio;
use App\Support\Excepciones\MotorExcepciones;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** ADM-16 motor de reglas de excepción (detecta, escala, cierra solo, avisa) + bandeja de excepciones. */
class ExcepcionesMotorTest extends StageAdminTestCase
{
    public function test_motor_de_reglas_y_bandeja_de_excepciones(): void
    {
        $this->empresa('test-sa-excepciones');
        $this->usuario('admin@sa-exc.test');
        $desp = $this->usuario('desp@sa-exc.test', 'despachador');
        $this->usuario('ope@sa-exc.test', 'operador');
        $this->usuario('moto@sa-exc.test', 'mensajero');
        $admin = $this->token('admin@sa-exc.test');
        $r = "{$this->base}/admin/reglas-excepcion";

        // Reglas: juego inicial (idempotente) y validación de parámetros por tipo.
        $this->como($admin)->postJson("{$r}/predeterminadas")->assertCreated()->assertJsonPath('data.creadas', 9);
        $this->como($admin)->postJson("{$r}/predeterminadas")->assertOk()->assertJsonPath('data.creadas', 0);
        $this->como($admin)->postJson($r, ['codigo' => 'X1', 'tipo' => 'SIN_LECTURA', 'descripcion' => 'x', 'severidad' => 'BAJA', 'parametros' => ['umbral_pct' => 50]])
            ->assertUnprocessable()->assertJsonValidationErrors('parametros');
        $this->como($admin)->postJson($r, ['codigo' => 'X2', 'tipo' => 'SIN_LECTURA', 'descripcion' => 'x', 'severidad' => 'BAJA', 'parametros' => ['estados' => ['ZZZ']]])
            ->assertUnprocessable()->assertJsonValidationErrors('parametros.estados.0');
        $reglas = $this->como($admin)->getJson($r)->assertOk()->assertJsonCount(9, 'data')
            ->assertJsonPath('tipos.7.evaluable', true) // SIN_SINCRONIZAR (dispositivos)
            ->collect('data')->keyBy('codigo');
        $this->assertSame('Sin lectura en 24 h en ALO, ALD, HUB, ARR', $reglas['SIN-LECT-24']['condicion_texto']);
        $this->assertSame('Al 80 % del plazo comprometido del servicio', $reglas['SLA-80']['condicion_texto']);

        // Escenario: A en almacén sin lectura hace 30 h (2 piezas), B con SLA al 83 % y un cambio sin
        // aprobar hace 5 h, C faltante de manifiesto, D leída después de entregada.
        [$a, $b, $c, $d] = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'y']);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'celular' => '70000001', 'canal_alta' => 'ADMIN']);
            $exp = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL', 'horas_compromiso' => 24, 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 2]);
            $nueva = fn (array $extra = []) => (new CreateGuiaAction)->handle([
                'canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                'sender_name' => 'Ana', 'sender_phone' => '70000001', 'sender_address' => 'x',
                'recipient_name' => 'Pedro', 'recipient_phone' => '76543210', 'recipient_address' => 'Calle 1',
                'origin_city' => $vvi->nombre, 'destination_city' => $lpb->nombre, 'weight_kg' => 1, ...$extra,
            ]);

            // Los eventos son inmutables: A se crea "hace 30 h" viajando en el tiempo.
            $this->travel(-30)->hours();
            $a = $nueva(['piezas' => [['peso_kg' => 1], ['peso_kg' => 2]]]);
            $this->moverA($a, 'ALO');
            $this->travelBack();

            $b = $nueva(['servicio_id' => $exp->id]);
            DB::table('guia')->where('id', $b->id)->update(['created_at' => now()->subHours(20)]);
            DB::table('solicitud_cambio_entrega')->insert(['guia_id' => $b->id, 'tipo' => 'INSTRUCCION', 'instrucciones' => 'Dejar en portería',
                'estado' => 'PENDIENTE_APROBACION', 'solicitado_en' => now()->subHours(5)]);

            $c = $nueva();
            $m = Manifiesto::create(['numero' => 9001, 'sucursal_origen_id' => $scz->id, 'sucursal_destino_id' => $lpz->id]);
            ManifiestoItem::create(['manifiesto_id' => $m->id, 'pieza_id' => $c->piezas()->value('id'), 'estado' => 'FALTANTE']);

            $d = $nueva();
            $this->moverA($d, 'ENT');
            DB::table('guia')->where('id', $d->id)->update(['entregada_en' => now()->subHours(2)]);
            Lectura::create(['tipo' => 'LLEGADA', 'pieza_id' => $d->piezas()->value('id'), 'codigo_leido' => 'X', 'leido_en' => now()->subHour()]);

            return [$a->id, $b->id, $c->id, $d->id];
        });
        tenancy()->end();

        // 1ª corrida (desde la API): 2 sin lectura + SLA + cambio + faltante + fuera de secuencia.
        $this->como($admin)->postJson("{$r}/evaluar")->assertOk()
            ->assertJsonPath('data.nuevas', 6)->assertJsonPath('data.escaladas', 0)
            ->assertJsonPath('data.por_tipo.SIN_LECTURA.nuevas', 2)
            ->assertJsonPath('data.por_tipo.RIESGO_SLA.nuevas', 1)
            ->assertJsonPath('data.por_tipo.CAMBIO_NO_APLICADO.nuevas', 1)
            ->assertJsonPath('data.por_tipo.FALTANTE_MANIFIESTO.nuevas', 1)
            ->assertJsonPath('data.por_tipo.FUERA_SECUENCIA.nuevas', 1);
        // Aviso por correo al rol de cada regla: el despachador recibe las 4 suyas en un solo correo.
        Mail::assertQueued(ExcepcionesDetectadas::class, fn ($m) => $m->hasTo('desp@sa-exc.test') && count($m->excepciones) === 4);
        Mail::assertQueued(ExcepcionesDetectadas::class, fn ($m) => $m->hasTo('ope@sa-exc.test') && count($m->excepciones) === 1);
        $this->como($admin)->postJson("{$r}/evaluar")->assertOk()->assertJsonPath('data.nuevas', 0); // no duplica

        $this->tenant->run(function () use ($a, $b) {
            $motor = new MotorExcepciones;
            // 20 h después (A lleva 50 h sin lectura): la regla de 48 h (ALTA) escala las dos de A.
            $this->travel(20)->hours();
            $res = $motor->evaluar(notificar: false);
            $this->assertSame([0, 2], [$res['nuevas'], $res['escaladas']]);
            $this->assertSame(['ALTA', 'ALTA'], Excepcion::where('guia_id', $a)->pluck('severidad')->all());

            // Se lee la pieza 1 → su excepción se cierra sola (ENCONTRADA); B se entrega → SLA y cambio se cierran.
            $p1 = Guia::find($a)->piezas()->where('nro_pieza', 1)->value('id');
            Lectura::create(['tipo' => 'UBICACION', 'pieza_id' => $p1, 'codigo_leido' => 'X', 'leido_en' => now()->addMinute()]);
            Guia::find($b)->update(['estado' => 'ENT']);
            $res = $motor->evaluar(notificar: false);
            $this->assertSame(3, $res['cerradas']);
            $this->assertSame('ENCONTRADA', Excepcion::where('pieza_id', $p1)->value('resolucion'));
            $this->assertSame(0, Excepcion::where('guia_id', $b)->where('estado', '<>', 'CERRADA')->count());
        });
        tenancy()->end();

        // Bandeja.
        $tDesp = $this->token('desp@sa-exc.test');
        $e = "{$this->base}/excepciones";
        $this->como($this->token('moto@sa-exc.test'))->getJson($e)->assertForbidden();

        $lista = $this->como($tDesp)->getJson($e)->assertOk()
            ->assertJsonCount(3, 'data') // A pieza 2 (ALTA), C faltante (ALTA), D fuera de secuencia (MEDIA)
            ->assertJsonPath('data.2.tipo', 'FUERA_SECUENCIA')
            ->assertJsonPath('meta.pendientes_por_severidad.ALTA', 2)
            ->json('data');
        $this->como($tDesp)->getJson("{$e}?tipo=FALTANTE_MANIFIESTO")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sucursal.abreviatura', 'LPZ');
        $sinLectura = collect($lista)->firstWhere('tipo', 'SIN_LECTURA');
        $this->como($tDesp)->getJson("{$e}?q=".urlencode(substr($sinLectura['pieza']['codigo'], -10)))->assertOk()->assertJsonCount(1, 'data');
        $this->como($tDesp)->getJson("{$e}?estado=CERRADA")->assertOk()->assertJsonCount(3, 'data');

        // Detalle con timeline; asignar (→ EN_GESTION, deja nota), comentar y resolver.
        $id = $sinLectura['id'];
        $this->como($tDesp)->getJson("{$e}/{$id}")->assertOk()
            ->assertJsonPath('data.regla.codigo', 'SIN-LECT-48')
            ->assertJsonPath('data.timeline.0.tipo', 'EVENTO')
            ->assertJsonPath('data.ultimo_evento.estado', 'ALO')
            ->assertJsonPath('data.ultimo_evento.hace_horas', 50);
        $this->como($tDesp)->patchJson("{$e}/{$id}", ['responsable_id' => $desp])->assertOk()
            ->assertJsonPath('data.estado', 'EN_GESTION')->assertJsonPath('data.responsable.id', $desp)
            ->assertJsonPath('data.notas.0.texto', 'Responsable: Desp, estado: EN_GESTION.');
        $this->como($tDesp)->postJson("{$e}/{$id}/notas", ['texto' => 'Buscando en el estante B'])->assertCreated()->assertJsonCount(2, 'data.notas');
        $this->como($tDesp)->postJson("{$e}/{$id}/resolver", ['resolucion' => 'PERDIDA'])->assertUnprocessable()->assertJsonValidationErrors('comentario');
        $this->como($tDesp)->postJson("{$e}/{$id}/resolver", ['resolucion' => 'RECLAMO', 'monto_reclamado' => 150])->assertOk()
            ->assertJsonPath('data.estado', 'CERRADA')->assertJsonPath('data.resolucion', 'RECLAMO')
            ->assertJsonPath('data.reclamos.0.tipo', 'PERDIDA');
        $this->como($tDesp)->postJson("{$e}/{$id}/resolver", ['resolucion' => 'ENCONTRADA'])->assertUnprocessable()->assertJsonValidationErrors('excepcion');
        $this->assertSame(1, $this->tenant->run(fn () => Reclamo::where('excepcion_id', $id)->where('monto_reclamado', 150)->count()));
        tenancy()->end();

        // Alta manual (ej. daño visto en el mostrador) y no duplica la abierta del mismo tipo.
        $codigoC = $this->tenant->run(fn () => Guia::find($c)->piezas()->value('codigo'));
        tenancy()->end();
        $this->como($tDesp)->postJson($e, ['tipo' => 'DANO', 'severidad' => 'MEDIA', 'codigo_pieza' => strtolower($codigoC), 'detalle' => 'Caja aplastada'])
            ->assertCreated()->assertJsonPath('data.estado', 'ABIERTA')->assertJsonPath('data.notas.0.texto', 'Registrada a mano.');
        $this->como($tDesp)->postJson($e, ['tipo' => 'DANO', 'severidad' => 'ALTA', 'codigo_pieza' => $codigoC, 'detalle' => 'otra vez'])
            ->assertUnprocessable()->assertJsonValidationErrors('tipo');
        // Conteo de abiertas por regla: el faltante sigue abierto; las de A ya se cerraron.
        $abiertas = $this->como($admin)->getJson($r)->assertOk()->collect('data')->pluck('excepciones_abiertas', 'codigo');
        $this->assertSame([1, 0, 0, 1], [$abiertas['FALTANTE'], $abiertas['SIN-LECT-48'], $abiertas['CAMBIO-4H'], $abiertas['SECUENCIA']]);
        $this->assertNotNull($d);
    }

    /** Deja la guía y sus piezas en `$estado` (un evento por pieza, ahora). */
    private function moverA(Guia $guia, string $estado): void
    {
        $guia->update(['estado' => $estado]);
        foreach ($guia->piezas as $p) {
            $guia->eventos()->create(['pieza_id' => $p->id, 'estado' => $estado, 'ocurrido_en' => now()]);
        }
    }
}
