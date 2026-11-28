<?php

namespace App\Support\Mensajero;

use App\Models\Guia;
use App\Models\Pieza;
use Illuminate\Support\Str;

/**
 * StageMESSENGER · MSG-14 Impresión de etiquetas: ZPL para impresoras térmicas Bluetooth (4x6", 203 dpi:
 * 812 x 1218 puntos). Una etiqueta por pieza, con el mismo contenido que la etiqueta PDF: código de
 * ruteo grande, código de la pieza (Code 128 y QR), "Bulto n de m", destinatario, origen → destino,
 * pago y remitente. La app manda el texto tal cual a la impresora.
 */
class EtiquetasZpl
{
    public function generar(Guia $g, ?string $piezaId = null): string
    {
        $g->loadMissing(['ciudadOrigen:id,nombre', 'ciudadDestino:id,nombre']);
        $piezas = Pieza::where('guia_id', $g->id)->when($piezaId, fn ($q) => $q->whereKey($piezaId))->orderBy('nro_pieza')->get();

        return $piezas->map(fn (Pieza $p) => $this->etiqueta($g, $p))->implode("\n");
    }

    private function etiqueta(Guia $g, Pieza $p): string
    {
        $t = fn (?string $s, int $max = 40) => $this->texto((string) $s, $max);
        $pago = match ($g->modalidad_pago) {
            'COD' => 'CONTRA ENTREGA Bs '.number_format((float) $g->monto_cod, 2), 'COLLECT' => 'POR COBRAR Bs '.number_format((float) $g->importe_total, 2),
            'CREDITO' => 'CREDITO', default => 'PAGADO',
        };
        $peso = $p->peso_kg !== null ? ' - '.rtrim(rtrim(number_format((float) $p->peso_kg, 2), '0'), '.').' kg' : '';

        return implode("\n", array_filter([
            '^XA',
            '^CI28',
            '^PW812',
            '^LL1218',
            $g->codigo_ruteo ? '^FO30,30^A0N,90,90^FB752,1,0,R^FD'.$t($g->codigo_ruteo, 20).'^FS' : null,
            '^FO30,140^BY3^BCN,140,Y,N,N^FD'.$t($p->codigo, 30).'^FS',
            '^FO30,340^A0N,50,50^FDBulto '.$p->nro_pieza.' de '.$g->total_piezas.$peso.'^FS',
            '^FO560,330^BQN,2,6^FDQA,'.$t($p->codigo, 30).'^FS',
            '^FO30,420^A0N,26,26^FDDESTINATARIO^FS',
            '^FO30,455^A0N,44,44^FD'.$t($g->destinatario['nombre'] ?? '', 30).'^FS',
            '^FO30,510^A0N,34,34^FD'.$t($g->destinatario['telefono'] ?? '', 20).'^FS',
            '^FO30,555^A0N,34,34^FB752,3,0,L^FD'.$t($g->destinatario['direccion'] ?? '', 120).'^FS',
            '^FO30,700^GB752,3,3^FS',
            '^FO30,720^A0N,26,26^FDORIGEN^FS^FO420,720^A0N,26,26^FDDESTINO^FS',
            '^FO30,755^A0N,40,40^FD'.$t($g->ciudadOrigen?->nombre, 18).'^FS^FO420,755^A0N,40,40^FD'.$t($g->ciudadDestino?->nombre, 18).'^FS',
            '^FO30,820^GB752,3,3^FS',
            '^FO30,840^A0N,40,40^FD'.$t($pago, 34).'^FS',
            '^FO30,910^A0N,26,26^FDREMITENTE^FS',
            '^FO30,945^A0N,32,32^FD'.$t(($g->remitente['nombre'] ?? '').' - '.($g->remitente['telefono'] ?? ''), 44).'^FS',
            '^FO30,1150^A0N,26,26^FDGuia '.$g->numero.'^FS',
            '^XZ',
        ]));
    }

    /** Sin los caracteres de control de ZPL (^ y ~) y sin saltos de línea. */
    private function texto(string $s, int $max): string
    {
        return Str::limit(trim(preg_replace('/[\^~\r\n]+/', ' ', $s)), $max, '');
    }
}
