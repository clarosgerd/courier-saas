<?php

namespace App\Jobs;

use App\Models\Guia;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Reemplaza GenerateShipmentLabel (T21). El QR/código de barras codifica el
 * `codigo` de la PIEZA (sección 6.1: "se etiqueta cada pieza, no cada guía"),
 * no el número de guía: un solo PDF con una página (4x6") por pieza.
 */
class GenerateGuiaLabel implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Guia $guia,
    ) {}

    public function handle(): void
    {
        $this->guia->load(['piezas' => fn ($q) => $q->orderBy('nro_pieza'), 'ciudadOrigen', 'ciudadDestino']);
        $piezas = $this->guia->piezas;
        $pieza = $piezas->first();

        $etiquetas = $piezas->map(fn ($p) => [
            'pieza' => $p,
            'qrDataUri' => 'data:image/svg+xml;base64,'.base64_encode(QrCode::size(180)->generate($p->codigo)),
        ]);

        $pdf = Pdf::loadView('labels.guia', [
            'guia' => $this->guia,
            'etiquetas' => $etiquetas,
        ])->setPaper([0, 0, 288, 432]); // 4in x 6in en puntos (72pt/in)

        // pieza.codigo trae un "/" literal (formato EMP-GUIA-PIEZA/TOTAL, sección
        // 6.1) -- bien para el QR, pero como nombre de archivo crea un subdirectorio
        // por error (bug real encontrado con el smoke test de esta fase: terminaba
        // guardando "labels/TES-00000001-1/1.pdf" en vez de un archivo plano).
        $path = 'labels/'.str_replace('/', '-', $pieza->codigo).'.pdf';
        Storage::disk('local')->put($path, $pdf->output());

        $this->guia->update([
            'label_path' => $path,
            'label_generated_at' => now(),
        ]);

        $this->guia->piezas()->update(['etiqueta_impresa' => true]);
    }
}
