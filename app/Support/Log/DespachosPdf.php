<?php

namespace App\Support\Log;

use App\Models\Despacho;
use App\Models\Manifiesto;
use App\Models\ManifiestoItem;
use App\Models\Pieza;
use App\Support\Calendario\Calendario;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/**
 * Manifiestos de un despacho: el detalle por destino final (LOG-09, MSG-21) y el PDF imprimible o para
 * compartir por WhatsApp (uno por destino final, con firmas).
 */
class DespachosPdf
{
    public function __construct(private Despachos $despachos) {}

    public function respuesta(Despacho $d): Response
    {
        $d->load(['transportista', 'sucursalOrigen', 'sucursalDestino', 'vehiculo']);
        $pdf = Pdf::loadView('pdf.manifiesto', ['d' => $d, 'manifiestos' => $this->manifiestos($d),
            'firmas' => $d->manifiestos()->get()->mapWithKeys(fn (Manifiesto $m) => [$m->id => $m->firma_url && Storage::disk('local')->exists($m->firma_url)
                ? 'data:image/png;base64,'.base64_encode(Storage::disk('local')->get($m->firma_url)) : null])])->setPaper('a4');

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"despacho-{$d->numero}.pdf\""]);
    }

    public function manifiestos(Despacho $d): array
    {
        return $d->manifiestos()->with('sucursalDestino:id,abreviatura,name')->orderBy('despacho_manifiesto.orden')->orderBy('manifiesto.id')->get()
            ->map(function (Manifiesto $m) use ($d) {
                $items = $m->items()->with(['contenedor', 'pieza.guia:id,numero,sucursal_destino_id'])->orderBy('id')->get();
                $piezas = $this->despachos->piezas($d, $m->id);

                return [
                    'id' => $m->id, 'numero' => $m->numero, 'estado' => $m->estado,
                    'destino' => $m->sucursalDestino ? ['id' => $m->sucursalDestino->id, 'abreviatura' => $m->sucursalDestino->abreviatura, 'nombre' => $m->sucursalDestino->name] : null,
                    /** Viene de otro despacho (transbordo). */
                    'transbordo' => (int) $m->pivot->orden > 1,
                    'se_queda' => $m->sucursal_destino_id === $d->sucursal_destino_id,
                    'entregado_a' => $m->entregado_a, 'firmado' => (bool) $m->firma_url,
                    'emitido_en' => $m->emitido_en ? Calendario::local($m->getRawOriginal('emitido_en')) : null,
                    'contenedores' => $items->whereNotNull('contenedor_id')->map(fn (ManifiestoItem $i) => [
                        'item_id' => $i->id, 'codigo' => $i->contenedor->codigo, 'tipo' => $i->contenedor->tipo, 'estado' => $i->estado,
                        'piezas' => Pieza::where('contenedor_id', $i->contenedor_id)->count(), 'precinto' => $i->contenedor->precinto,
                        'peso_kg' => $i->contenedor->peso_kg !== null ? (float) $i->contenedor->peso_kg : null,
                    ])->values()->all(),
                    'piezas_sueltas' => $items->whereNotNull('pieza_id')->map(fn (ManifiestoItem $i) => [
                        'item_id' => $i->id, 'codigo' => $i->pieza->codigo, 'guia' => $i->pieza->guia?->numero, 'estado' => $i->estado,
                        'peso_kg' => $i->pieza->peso_kg !== null ? (float) $i->pieza->peso_kg : null,
                    ])->values()->all(),
                    'total_piezas' => $piezas->count(), 'peso_kg' => round((float) $piezas->sum('peso_kg'), 2),
                ];
            })->values()->all();
    }
}
