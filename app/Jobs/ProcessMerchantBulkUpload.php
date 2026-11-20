<?php

namespace App\Jobs;

use App\Actions\CreateGuiaAction;
use App\Models\BulkUploadLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * T62 del plan -- carga masiva CSV de guías para un comercio. En cola (no
 * bloquea el request de subida, un CSV de cientos de filas puede tardar) --
 * mismo criterio que GenerateShipmentLabel (T21). Deja un BulkUploadLog con
 * fila por fila de lo que falló, nunca "se subió" a secas: el comercio tiene
 * que poder saber exactamente qué filas no entraron y por qué.
 */
class ProcessMerchantBulkUpload implements ShouldQueue
{
    use Queueable;

    private const COLUMNAS_REQUERIDAS = [
        'sender_name', 'sender_phone', 'sender_address',
        'recipient_name', 'recipient_phone', 'recipient_address',
        'origin_city', 'destination_city',
    ];

    public function __construct(
        public int $merchantId,
        public string $storedPath,
        public string $originalFilename,
    ) {}

    public function handle(CreateGuiaAction $action): void
    {
        $lineas = array_map('str_getcsv', file(Storage::disk('local')->path($this->storedPath)));
        $encabezado = array_map('trim', array_shift($lineas));

        $errores = [];
        $exitosas = 0;

        foreach ($lineas as $indice => $fila) {
            $numeroDeFila = $indice + 2; // +1 por el encabezado, +1 porque las filas de CSV son 1-indexed para quien lo abre en Excel.

            if ($fila === [null] || $fila === false) {
                continue; // linea en blanco al final del archivo, no es un error.
            }

            if (count($fila) !== count($encabezado)) {
                $errores[] = ['fila' => $numeroDeFila, 'error' => 'Número de columnas no coincide con el encabezado.'];

                continue;
            }

            $datos = array_combine($encabezado, $fila);

            try {
                $validado = Validator::make($datos, [
                    'sender_name' => ['required', 'string'],
                    'sender_phone' => ['required', 'string'],
                    'sender_address' => ['required', 'string'],
                    'recipient_name' => ['required', 'string'],
                    'recipient_phone' => ['required', 'string'],
                    'recipient_address' => ['required', 'string'],
                    'origin_city' => ['required', 'string'],
                    'destination_city' => ['required', 'string'],
                    'weight_kg' => ['nullable', 'numeric', 'min:0'],
                    'cod_amount' => ['nullable', 'numeric', 'min:0'],
                ])->validate();

                $action->handle([...$validado, 'merchant_user_id' => $this->merchantId, 'canal' => 'API']);
                $exitosas++;
            } catch (Throwable $e) {
                $errores[] = ['fila' => $numeroDeFila, 'error' => $e->getMessage()];
            }
        }

        BulkUploadLog::create([
            'merchant_id' => $this->merchantId,
            'filename' => $this->originalFilename,
            'total_rows' => count($lineas),
            'success_count' => $exitosas,
            'errors' => $errores ?: null,
        ]);

        Storage::disk('local')->delete($this->storedPath);
    }
}
