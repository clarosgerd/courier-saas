<?php

namespace App\Support\Facturacion;

use App\Models\Branch;
use App\Models\Factura;
use App\Models\FacturaDetalle;
use App\Support\ParametrosEmpresa;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * El PDF de la factura (representación gráfica). ERPbo no devuelve PDF: devuelve el XML firmado,
 * la cabecera (número, CUF, fecha, leyenda) y la URL de consulta del SIN para el QR; con eso se
 * arma la factura en formato carta con los datos que pide el SIN.
 *
 * Las facturas del facturador simulado salen con el mismo formato, marcadas "sin valor fiscal".
 */
class RepresentacionGrafica
{
    /** Texto fijo del SIN para la modalidad en línea (ERPbo lo manda en `leyendaEstado`, a veces mal codificado). */
    public const LEYENDA_EN_LINEA = 'Este documento es la Representación Gráfica de un Documento Fiscal Digital emitido en una modalidad de facturación en línea';

    public const LEYENDA_PAIS = 'ESTA FACTURA CONTRIBUYE AL DESARROLLO DEL PAÍS, EL USO ILÍCITO SERÁ SANCIONADO PENALMENTE DE ACUERDO A LEY';

    public function __construct(private CodigosSin $codigos) {}

    public function disponible(Factura $f): bool
    {
        return in_array($f->estado, ['EMITIDA', 'ANULADA'], true) && filled($f->erp_cuf);
    }

    public function pdf(Factura $f): Response
    {
        // Con la fuente recortada a lo que se usa: el PDF pesa ~40 KB en vez de ~900.
        return Pdf::setOption('enable_font_subsetting', true)->loadView('pdf.factura', $this->datos($f))->setPaper('letter')
            ->stream('factura-'.($f->erp_numero ?: $f->id).'.pdf');
    }

    /** @return array<string, mixed> */
    public function datos(Factura $f): array
    {
        $r = $f->erp_respuesta ?? [];
        $cab = $r['facturaElectronicaCompraVenta']['cabecera'] ?? [];
        $simulada = (bool) ($r['simulado'] ?? false);
        $xml = $this->xml($f);
        $valor = fn (string $campo) => self::texto($xml[$campo] ?? $cab[$campo] ?? null);

        $pv = $this->codigos->puntoDeVenta($f);
        $sucursal = $valor('codigoSucursal') ?? (string) ($pv['sucursal'] ?? 0);
        $lineas = array_map(fn (FacturaDetalle $l) => [
            'codigo' => $l->codigo_producto ?: $l->concepto,
            'cantidad' => (float) $l->cantidad,
            'unidad' => (int) $l->unidad_medida === 58 || ! $l->unidad_medida ? 'UNIDAD (SERVICIOS)' : (string) $l->unidad_medida,
            'descripcion' => $this->codigos->descripcion($l),
            'precio' => (float) $l->precio_unitario,
            'descuento' => (float) $l->descuento,
            'subtotal' => (float) $l->subtotal,
        ], $f->lineas());
        $total = round(array_sum(array_column($lineas, 'subtotal')), 2);
        $urlQr = $r['url_qr'] ?? null;

        return [
            'simulada' => $simulada,
            // La nota de crédito (sector 24) lleva otro título, los datos de la factura de origen y el crédito fiscal (13 %).
            'nota_credito' => $nota = $f->tipo === 'NOTA_CREDITO',
            'origen' => $nota && ($o = $f->facturaOrigen) ? [
                'numero' => $o->erp_numero, 'cuf' => $o->erp_cuf, 'fecha' => $o->emitida_en?->timezone('America/La_Paz')->format('d/m/Y h:i A'),
            ] : null,
            // Regularización de una factura manual de contingencia: el talonario y el número entregado.
            'contingencia' => $f->cafc ? ['cafc' => $f->cafc, 'numero' => $f->numero_cafc, 'fecha' => $f->fecha_cafc?->timezone('America/La_Paz')->format('d/m/Y h:i A')] : null,
            'anulada' => $f->estado === 'ANULADA',
            'emisor' => [
                'razon_social' => $valor('razonSocialEmisor') ?? (ParametrosEmpresa::valor('datos', 'razon_social') ?: tenant('name')),
                'nit' => $valor('nitEmisor') ?? ParametrosEmpresa::valor('datos', 'nit'),
                'sucursal' => $sucursal === '0' ? 'CASA MATRIZ' : 'SUCURSAL Nº '.$sucursal,
                'punto_venta' => $valor('codigoPuntoVenta') ?? (string) ($pv['punto_venta'] ?? 0),
                'direccion' => $valor('direccion') ?? ($f->sucursal_id ? Branch::whereKey($f->sucursal_id)->value('address') : null) ?? ParametrosEmpresa::valor('datos', 'direccion'),
                'telefono' => $valor('telefono') ?? ParametrosEmpresa::valor('datos', 'telefono'),
                'municipio' => $valor('municipio'),
            ],
            'numero' => $f->erp_numero,
            'cuf' => $f->erp_cuf,
            'fecha' => $f->emitida_en?->timezone('America/La_Paz')->format('d/m/Y h:i A'),
            // Como se emitió (sin datos va "CONTROL TRIBUTARIO" 99002); la simulada, con lo de la factura.
            'comprador' => [
                'razon_social' => $valor('nombreRazonSocial') ?? ($f->razon_social ?: 'S/N'),
                'documento' => $valor('numeroDocumento') ?? ($f->nit_ci ?: '0'),
                'complemento' => $valor('complemento') ?? ($xml ? null : $f->complemento),
                'codigo' => $valor('codigoCliente') ?? ($f->cliente?->codigo ?: ($f->nit_ci ?: '0')),
            ],
            'lineas' => $lineas,
            'total' => $total,
            'en_letras' => MontoEnLetras::bolivianos($total),
            'credito_fiscal' => round($total * 0.13, 2),
            'leyenda' => $valor('leyenda'),
            'leyenda_estado' => self::LEYENDA_EN_LINEA,
            'leyenda_pais' => self::LEYENDA_PAIS,
            'qr' => $urlQr ? 'data:image/svg+xml;base64,'.base64_encode((string) QrCode::size(120)->margin(0)->generate($urlQr)) : null,
            'empresa' => tenant('name') ?? config('app.name'),
        ];
    }

    /** @return array<string, string> la cabecera del XML firmado (texto correcto en UTF-8; la del JSON a veces llega mal codificada) */
    private function xml(Factura $f): array
    {
        if (! $f->erp_xml) {
            return [];
        }
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($f->erp_xml, options: LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if (! $doc || ! isset($doc->cabecera)) {
            return [];
        }
        $out = [];
        foreach ($doc->cabecera->children() as $nodo) {
            $out[$nodo->getName()] = (string) $nodo;
        }

        return $out;
    }

    /** Valor de la cabecera como texto (los nulos del XML llegan como `{"@xsi:nil": "true"}` o vacíos). */
    private static function texto(mixed $v): ?string
    {
        if (is_array($v) || $v === null) {
            return null;
        }
        $v = trim((string) $v);

        return $v === '' || str_contains($v, "\u{FFFD}") ? null : $v;
    }
}
