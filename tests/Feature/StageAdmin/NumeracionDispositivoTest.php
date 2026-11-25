<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Guia;
use Illuminate\Support\Facades\Auth;

/** ADM-18 · MSG-14: rangos de numeración por celular y guías numeradas sin conexión. */
class NumeracionDispositivoTest extends StageAdminTestCase
{
    private const CEL = 'android-numera-0001';

    /** Los headers quedan puestos entre requests: cada `como()` arranca sin el del celular. */
    protected function como(string $token): static
    {
        return parent::como($token)->withoutHeader('X-Dispositivo')->withoutHeader('Idempotency-Key');
    }

    public function test_el_celular_numera_con_su_rango_y_el_servidor_lo_valida(): void
    {
        $this->empresa('test-sa-num-disp');
        $this->usuario('admin@sa-nd.test');
        $this->usuario('moto@sa-nd.test', 'mensajero');
        [$origen, $destino] = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);

            return [$vvi->nombre, Ciudad::where('codigo', 'LPB')->value('nombre')];
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-nd.test');
        Auth::forgetGuards();
        $tMoto = $this->postJson("{$this->base}/login", ['email' => 'moto@sa-nd.test', 'password' => 'Clave2026x', 'dispositivo' => self::CEL])->json('token');
        $cel = fn (array $h = []) => $this->como($tMoto)->withHeaders(['X-Dispositivo' => self::CEL, ...$h]);
        $guia = fn (array $extra = []) => [
            'sender_name' => 'Ana', 'sender_phone' => '70000001', 'sender_address' => 'Av. 1',
            'recipient_name' => 'Pedro', 'recipient_phone' => '76543210', 'recipient_address' => 'Calle 2',
            'origin_city' => $origen, 'destination_city' => $destino, 'weight_kg' => 1, ...$extra,
        ];

        $dispositivo = $cel()->postJson("{$this->base}/dispositivos", ['identificador' => self::CEL, 'modelo' => 'Moto G'])->assertCreated()->json('data.id');
        $n = "{$this->base}/admin/numeracion";
        // Solo a un celular aprobado, y solo guías.
        $this->como($admin)->postJson($n, ['tipo' => 'GUIA', 'dispositivo_id' => $dispositivo, 'desde' => 500, 'hasta' => 509])
            ->assertUnprocessable()->assertJsonValidationErrors('dispositivo_id');
        $this->como($admin)->postJson("{$this->base}/admin/dispositivos/{$dispositivo}/aprobar")->assertOk();
        $this->como($admin)->postJson($n, ['tipo' => 'AWB', 'dispositivo_id' => $dispositivo, 'desde' => 500, 'hasta' => 509])
            ->assertUnprocessable()->assertJsonValidationErrors('tipo');
        $this->como($admin)->postJson($n, ['tipo' => 'GUIA', 'dispositivo_id' => $dispositivo, 'desde' => 500, 'hasta' => 509])
            ->assertCreated()->assertJsonPath('data.dispositivo.usuario', 'Moto')->assertJsonPath('data.siguiente', 500);

        // La numeración del servidor no usa la banda del celular (y su rango automático arranca después).
        $this->como($admin)->postJson("{$this->base}/shipments", $guia())->assertCreated()->assertJsonPath('data.numero', 510)
            ->assertJsonPath('data.canal', 'MOSTRADOR');

        // La app consulta su numeración (pantalla sin conexión).
        $this->como($tMoto)->getJson("{$this->base}/dispositivos/numeracion")->assertUnprocessable();
        $cel()->getJson("{$this->base}/dispositivos/numeracion")->assertOk()
            ->assertJsonPath('data.rangos.0.siguiente', 500)->assertJsonPath('data.disponibles', 10)->assertJsonPath('data.aviso', null);

        // Sincroniza una guía numerada sin conexión (503): canal APP, ya recogida; el reintento no duplica.
        $creada = $cel(['Idempotency-Key' => 'sync-503'])->postJson("{$this->base}/shipments", $guia(['numero' => 503]))->assertCreated()
            ->assertJsonPath('data.numero', 503)->assertJsonPath('data.canal', 'APP')->assertJsonPath('data.estado', 'REC')->json('data.id');
        $cel(['Idempotency-Key' => 'sync-503'])->postJson("{$this->base}/shipments", $guia(['numero' => 503]))->assertJsonPath('data.id', $creada);
        $this->assertSame(1, $this->tenant->run(fn () => Guia::where('numero', 503)->count()));
        tenancy()->end();

        // Número repetido, fuera de su banda, o traído sin celular → 422.
        $cel(['Idempotency-Key' => 'otra'])->postJson("{$this->base}/shipments", $guia(['numero' => 503]))->assertUnprocessable()->assertJsonValidationErrors('numero');
        $cel()->postJson("{$this->base}/shipments", $guia(['numero' => 510]))->assertUnprocessable()->assertJsonValidationErrors('numero');
        $this->como($admin)->postJson("{$this->base}/shipments", $guia(['numero' => 504]))->assertUnprocessable()->assertJsonValidationErrors('numero');

        // Fuera de orden: el siguiente queda en el mayor usado + 1; con 1 libre de 10, la app avisa.
        $cel()->postJson("{$this->base}/shipments", $guia(['numero' => 501]))->assertCreated();
        $cel()->getJson("{$this->base}/dispositivos/numeracion")->assertOk()->assertJsonPath('data.rangos.0.siguiente', 504);
        $cel()->postJson("{$this->base}/shipments", $guia(['numero' => 508]))->assertCreated();
        $cel()->getJson("{$this->base}/dispositivos/numeracion")->assertOk()
            ->assertJsonPath('data.disponibles', 1)->assertJsonPath('data.aviso', 'Te quedan 1 números: pedile más a tu supervisor.');
        $this->como($admin)->getJson("{$n}?dispositivo_id={$dispositivo}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.alerta', true);
    }
}
