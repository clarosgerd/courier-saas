<?php

namespace App\Actions;

use App\Models\Shipment;
use Illuminate\Support\Str;

/**
 * T18 del plan -- punto de entrada unico para crear una guia, pensado para que
 * tanto el Admin Courier (Blade/Livewire, todavia no construido) como esta API
 * lo invoquen por igual, sin duplicar logica (Domain Actions compartidas, ver
 * charter). shipping_fee (motor de tarifas) y el primer shipment_event los pone
 * solo el modelo (Shipment::booted()) -- son invariantes que tienen que valer
 * sin importar quien llame a esto, no algo que dependa de pasar por la Action.
 */
class CreateShipmentAction
{
    /**
     * @param  array{
     *     sender_name: string, sender_phone: string, sender_address: string, merchant_code?: ?string,
     *     recipient_name: string, recipient_phone: string, recipient_address: string,
     *     origin_city: string, destination_city: string, origin_department?: ?string, destination_department?: ?string,
     *     weight_kg?: ?float, length_cm?: ?float, width_cm?: ?float, height_cm?: ?float,
     *     payment_type?: string, cod_amount?: float, courier_id?: ?int,
     * } $data
     */
    public function handle(array $data): Shipment
    {
        return Shipment::create([
            ...$data,
            'tracking_number' => $data['tracking_number'] ?? $this->generarTrackingNumber(),
        ]);
    }

    private function generarTrackingNumber(): string
    {
        do {
            $candidato = 'GU'.Str::upper(Str::random(8));
        } while (Shipment::where('tracking_number', $candidato)->exists());

        return $candidato;
    }
}
