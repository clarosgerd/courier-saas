<?php

namespace App\Jobs;

use App\Models\Shipment;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * T21 del plan: etiqueta térmica 4x6 con QR, generada en cola (Horizon sigue
 * bloqueado en Windows, ver T07 — corre igual con queue:work). El QR codifica
 * el tracking_number tal cual (no una URL): es lo que cualquier escáner de
 * bodega/mensajero necesita leer para buscar la guía, sin depender de que el
 * dominio público del tenant esté resuelto en ese momento.
 */
class GenerateShipmentLabel implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Shipment $shipment,
    ) {}

    public function handle(): void
    {
        // dompdf no renderiza un <svg> inline de forma confiable (probado: el PDF
        // salía sin el QR, sin error) -- como <img> con data URI si funciona, via
        // php-svg-lib (dependencia real de dompdf, no hace falta GD/Imagick).
        $qrSvg = QrCode::size(180)->generate($this->shipment->tracking_number);
        $qrDataUri = 'data:image/svg+xml;base64,'.base64_encode($qrSvg);

        $pdf = Pdf::loadView('labels.shipment', [
            'shipment' => $this->shipment,
            'qrDataUri' => $qrDataUri,
        ])->setPaper([0, 0, 288, 432]); // 4in x 6in en puntos (72pt/in)

        $path = "labels/{$this->shipment->tracking_number}.pdf";
        Storage::disk('local')->put($path, $pdf->output());

        $this->shipment->update([
            'label_path' => $path,
            'label_generated_at' => now(),
        ]);
    }
}
