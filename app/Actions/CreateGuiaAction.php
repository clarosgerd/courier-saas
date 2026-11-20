<?php

namespace App\Actions;

use App\Events\GuiaCreated;
use App\Jobs\GenerateGuiaLabel;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pieza;
use App\Support\Guias\ResuelveUbicacionGuia;
use App\Support\Tarifas\TarifaResolver;
use Illuminate\Support\Facades\Auth;

/**
 * Reemplaza CreateShipmentAction (T18). Crea 1 guia + su única pieza (el
 * flujo real hoy sigue siendo "una guía, un paquete"; nada impide más
 * adelante extenderlo a N piezas, el esquema ya lo soporta). El peso/medidas
 * viven en la pieza, no en la guía (a diferencia de `shipments`), así que la
 * tarifa se calcula DESPUÉS de crear la pieza, no antes (TarifaResolver,
 * fase 3, necesita leerla vía `fn_peso_tarifable`).
 */
class CreateGuiaAction
{
    public function __construct(
        private ResuelveUbicacionGuia $ubicacion = new ResuelveUbicacionGuia,
        private TarifaResolver $tarifas = new TarifaResolver,
    ) {}

    /**
     * @param  array{
     *     sender_name: string, sender_phone: string, sender_address: string,
     *     cliente_id?: ?int, merchant_user_id?: ?int,
     *     recipient_name: string, recipient_phone: string, recipient_address: string,
     *     origin_city: string, destination_city: string,
     *     weight_kg?: ?float, length_cm?: ?float, width_cm?: ?float, height_cm?: ?float,
     *     payment_type?: string, cod_amount?: float, courier_id?: ?int, branch_id?: ?int,
     *     canal?: string, external_platform?: ?string, external_order_id?: ?string, servicio_id?: ?int,
     * } $data
     */
    public function handle(array $data): Guia
    {
        $cliente = $this->resolverCliente($data);
        $canal = $data['canal'] ?? 'WEB';
        $sucursalId = $data['branch_id'] ?? $this->ubicacion->sucursalPorDefectoId();

        $modalidadPago = ($data['payment_type'] ?? 'cod') === 'cod' && ($data['cod_amount'] ?? 0) > 0
            ? 'COD' : 'PREPAGO';

        $guia = Guia::create([
            'cliente_id' => $cliente->id,
            'canal' => $canal,
            // MOSTRADOR: el cliente trae el paquete, ya está en la sucursal (REC).
            // Cualquier otro canal: todavía no hay nadie físicamente con el paquete (PRE).
            'estado' => $canal === 'MOSTRADOR' ? 'REC' : 'PRE',
            'remitente' => [
                'nombre' => $data['sender_name'], 'telefono' => $data['sender_phone'], 'direccion' => $data['sender_address'],
            ],
            'destinatario' => [
                'nombre' => $data['recipient_name'], 'telefono' => $data['recipient_phone'], 'direccion' => $data['recipient_address'],
            ],
            'sucursal_origen_id' => $sucursalId,
            'sucursal_destino_id' => $sucursalId,
            'ciudad_origen_id' => $this->ubicacion->ciudadId($data['origin_city'] ?? null, 'guia nueva: origin_city'),
            'ciudad_destino_id' => $this->ubicacion->ciudadId($data['destination_city'] ?? null, 'guia nueva: destination_city'),
            'total_piezas' => 1,
            'peso_real_kg' => $data['weight_kg'] ?? null,
            'modalidad_pago' => $modalidadPago,
            'monto_cod' => $modalidadPago === 'COD' ? $data['cod_amount'] : 0,
            'courier_id' => $data['courier_id'] ?? null,
            'external_platform' => $data['external_platform'] ?? null,
            'external_order_id' => $data['external_order_id'] ?? null,
            'servicio_id' => $data['servicio_id'] ?? null,
        ]);

        $pieza = Pieza::create([
            'guia_id' => $guia->id,
            'estado' => $guia->estado,
            'peso_kg' => $data['weight_kg'] ?? null,
            'largo_cm' => $data['length_cm'] ?? null,
            'ancho_cm' => $data['width_cm'] ?? null,
            'alto_cm' => $data['height_cm'] ?? null,
        ]);

        $calculo = $this->tarifas->resolve($guia->fresh(['piezas', 'cliente', 'servicio', 'sucursalOrigen']));
        $guia->update([
            'importe_flete' => $calculo['flete'],
            'importe_recargos' => $calculo['recargos'],
            'importe_total' => round($calculo['flete'] + $calculo['recargos'], 2),
            'peso_volumetrico_kg' => $calculo['peso_volumetrico_kg'],
            'peso_tarifable_kg' => $calculo['peso_tarifable_kg'],
        ]);

        if ($calculo['flete'] > 0) {
            $guia->cargos()->create(['concepto' => 'FLETE', 'importe' => $calculo['flete']]);
        }
        foreach ($calculo['detalle_recargos'] as $recargo) {
            $guia->cargos()->create(['concepto' => $recargo['concepto'], 'importe' => $recargo['importe']]);
        }

        $guia->eventos()->create([
            'pieza_id' => $pieza->id,
            'estado' => $guia->estado,
            'ocurrido_en' => now(),
            'user_id' => Auth::id(),
            'descripcion' => 'Guía creada',
        ]);

        GuiaCreated::dispatch($guia);
        GenerateGuiaLabel::dispatch($guia);

        return $guia->fresh();
    }

    private function resolverCliente(array $data): Cliente
    {
        if (! empty($data['cliente_id'])) {
            return Cliente::findOrFail($data['cliente_id']);
        }

        if (! empty($data['merchant_user_id'])) {
            return Cliente::firstOrCreate(
                ['user_id' => $data['merchant_user_id']],
                ['tipo_persona' => 'CORPORATIVO', 'nombre' => $data['sender_name'], 'razon_social' => $data['sender_name'], 'canal_alta' => 'ADMIN'],
            );
        }

        // Ventanilla u otro canal sin comercio ni cliente explícito: igual
        // resguardo que la migración de datos de la fase 2 -- busca por
        // celular antes de crear uno nuevo, para no duplicar al mismo
        // remitente en cada guía que trae a mostrador.
        return Cliente::firstOrCreate(
            ['celular' => $data['sender_phone']],
            ['tipo_persona' => 'NATURAL', 'nombre' => $data['sender_name'], 'canal_alta' => $data['canal'] ?? 'MOSTRADOR'],
        );
    }
}
