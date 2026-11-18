<?php

namespace App\Actions;

use App\Models\Manifest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** T19 del plan. Arranca vacio ('open', en bodega) -- las guias se agregan con AddShipmentToManifestAction. */
class CreateManifestAction
{
    /**
     * @param  array{origin_city: string, destination_city: string, origin_department: string, destination_department: string, courier_id?: ?int}  $data
     */
    public function handle(array $data): Manifest
    {
        return Manifest::create([
            ...$data,
            'code' => $this->generarCodigo(),
            'created_by_user_id' => Auth::id(),
        ]);
    }

    private function generarCodigo(): string
    {
        do {
            $candidato = 'MF'.Str::upper(Str::random(8));
        } while (Manifest::where('code', $candidato)->exists());

        return $candidato;
    }
}
