<?php

namespace App\Support\Reportes;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * ADM-17 -- catálogo de reportes y exportación (Excel con OpenSpout, en streaming; PDF con DomPDF).
 *
 * "Reporte ATT" (spec) no está: la spec solo lo nombra; hace falta el formato oficial que pide la
 * ATT para implementarlo sin inventar columnas.
 */
class CatalogoReportes
{
    /** Tope de filas del PDF (pensado para imprimir; para todo, Excel). */
    public const MAX_FILAS_PDF = 2000;

    /** @return array<string, Reporte> */
    public static function todos(): array
    {
        return collect([
            new EnviosPorPeriodo, new ProductividadMensajero, new EntregasATiempo,
            new MotivosNoEntrega, new VentasPorCliente, new CobrosPorMedio,
        ])->keyBy(fn (Reporte $r) => $r->clave())->all();
    }

    public static function buscar(string $clave): ?Reporte
    {
        return self::todos()[$clave] ?? null;
    }

    /** Genera el archivo en el disco local (temporal) y devuelve [ruta absoluta, nombre de descarga, mime]. */
    public static function exportar(Reporte $reporte, array $filtros, string $formato): array
    {
        $nombre = Str::slug($reporte->nombre()).'-'.now()->format('Ymd-His').'.'.$formato;
        $ruta = Storage::disk('local')->path('reportes/'.Str::uuid().'.'.$formato);
        @mkdir(dirname($ruta), 0775, true);

        if ($formato === 'xlsx') {
            $writer = new Writer;
            $writer->openToFile($ruta);
            $writer->addRow(Row::fromValuesWithStyle(array_values($reporte->columnas()), new Style(fontBold: true)));
            foreach ($reporte->filas($filtros) as $fila) {
                $writer->addRow(Row::fromValues(array_map(fn ($c) => $fila[$c] ?? null, array_keys($reporte->columnas()))));
            }
            $writer->close();

            return [$ruta, $nombre, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
        }

        $filas = [];
        foreach ($reporte->filas($filtros) as $fila) {
            if (count($filas) >= self::MAX_FILAS_PDF) {
                break;
            }
            $filas[] = $fila;
        }
        file_put_contents($ruta, Pdf::loadView('reportes.tabla', [
            'reporte' => $reporte, 'filtros' => $filtros, 'filas' => $filas, 'resumen' => $reporte->resumen($filtros),
            'truncado' => count($filas) >= self::MAX_FILAS_PDF, 'empresa' => tenant('name'),
        ])->setPaper('a4', count($reporte->columnas()) > 6 ? 'landscape' : 'portrait')->output());

        return [$ruta, $nombre, 'application/pdf'];
    }
}
