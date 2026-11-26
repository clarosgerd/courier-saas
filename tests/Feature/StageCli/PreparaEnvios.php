<?php

namespace Tests\Feature\StageCli;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\TarifaSeguro;
use Illuminate\Support\Carbon;

/**
 * Escenario de los envíos de StageCLI: martes 1/12/2026 10:00, tarifa Santa Cruz → La Paz (Bs 40)
 * en Express y Estándar, seguro electrónico, y un cliente persona con su dirección de recojo.
 */
trait PreparaEnvios
{
    private int $vvi;

    private int $lpb;

    private int $scz;

    private int $lpz;

    private int $exp;

    private int $std;

    private string $token;

    private int $casa;

    private function preparar(string $empresa): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
        $this->empresa($empresa);
        [$this->vvi, $this->lpb, $this->scz, $this->lpz, $this->exp, $this->std] = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'Av. Cañoto 123']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'Av. Arce 1']);
            $exp = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL', 'horas_compromiso' => 24, 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $std = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5, 'admite_seguro' => false]);
            foreach ([$exp, $std] as $s) {
                $t = Tarifario::create(['nombre' => $s->nombre, 'servicio_id' => $s->id, 'metodo' => 'MATRIZ', 'vigente_desde' => '2026-01-01']);
                TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 40, 'importe_kg_adicional' => 0]);
                TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $lpb->id, 'ciudad_destino_id' => $vvi->id, 'peso_desde' => 0, 'importe_base' => 40, 'importe_kg_adicional' => 0]);
            }
            TarifaSeguro::create(['categoria' => 'ELECTRONICO', 'tasa' => 0.015, 'prima_minima' => 10]);

            return [$vvi->id, $lpb->id, $scz->id, $lpz->id, $exp->id, $std->id];
        });
        tenancy()->end();
        $this->token = $this->registrarPersona('6543210', '71234567', ['direccion' => [
            'alias' => 'Casa', 'ciudad_id' => $this->vvi, 'calle' => 'Los Pinos', 'numero' => '245', 'lat' => -17.75, 'lng' => -63.15,
        ]]);
        $this->casa = $this->como($this->token)->getJson("{$this->base}/cli/direcciones")->json('data.0.id');
    }

    /** Body de `POST /cli/envios` (recojo hoy por la tarde, sobre a La Paz, pago QR). */
    private function envio(array $extra = []): array
    {
        return array_replace_recursive([
            'entrega_courier' => 'RECOJO',
            'recojo' => ['direccion_id' => $this->casa, 'fecha' => '2026-12-01', 'desde' => '14:00', 'hasta' => '19:00', 'nota' => 'Tocar timbre'],
            'destinatario' => ['nombre' => 'Ana Flores', 'celular' => '76543298', 'documento' => '7845123'],
            'entrega' => ['direccion' => ['ciudad_id' => $this->lpb, 'calle' => 'Av. Arce', 'numero' => '2450', 'referencia' => 'Torre Sol', 'lat' => -16.51, 'lng' => -68.12]],
            'piezas' => [['tipo_embalaje' => 'SOBRE', 'peso_kg' => 0.3, 'descripcion' => 'Documentos']],
            'servicio_id' => $this->exp,
            'pago' => ['medio' => 'QR'],
            'factura' => ['nit_ci' => '6543210', 'razon_social' => 'QUISPE'],
        ], $extra);
    }
}
