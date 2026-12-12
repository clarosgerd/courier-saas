<?php

namespace App\Support\Facturacion;

/** "Son: TREINTA Y CINCO 50/100 BOLIVIANOS", como lo pide la representación gráfica de la factura. */
final class MontoEnLetras
{
    private const UNIDADES = ['', 'UNO', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE', 'DIEZ',
        'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE', 'DIECISÉIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE', 'VEINTE',
        'VEINTIUNO', 'VEINTIDÓS', 'VEINTITRÉS', 'VEINTICUATRO', 'VEINTICINCO', 'VEINTISÉIS', 'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE'];

    private const DECENAS = [3 => 'TREINTA', 4 => 'CUARENTA', 5 => 'CINCUENTA', 6 => 'SESENTA', 7 => 'SETENTA', 8 => 'OCHENTA', 9 => 'NOVENTA'];

    private const CENTENAS = [1 => 'CIENTO', 2 => 'DOSCIENTOS', 3 => 'TRESCIENTOS', 4 => 'CUATROCIENTOS', 5 => 'QUINIENTOS',
        6 => 'SEISCIENTOS', 7 => 'SETECIENTOS', 8 => 'OCHOCIENTOS', 9 => 'NOVECIENTOS'];

    public static function bolivianos(float $monto): string
    {
        $centavos = (int) round($monto * 100);
        $entero = intdiv($centavos, 100);

        return trim(self::numero($entero)).' '.sprintf('%02d', $centavos % 100).'/100 BOLIVIANOS';
    }

    public static function numero(int $n): string
    {
        if ($n === 0) {
            return 'CERO';
        }
        $partes = [];
        foreach ([[1_000_000_000_000, 'BILLÓN', 'BILLONES'], [1_000_000, 'MILLÓN', 'MILLONES']] as [$base, $uno, $varios]) {
            if ($n >= $base) {
                $q = intdiv($n, $base);
                $partes[] = $q === 1 ? "UN {$uno}" : self::numero($q)." {$varios}";
                $n %= $base;
            }
        }
        if ($n >= 1000) {
            $q = intdiv($n, 1000);
            $partes[] = $q === 1 ? 'MIL' : self::menorQueMil($q, true).' MIL';
            $n %= 1000;
        }
        if ($n > 0) {
            $partes[] = self::menorQueMil($n);
        }

        return implode(' ', $partes);
    }

    /** @param  bool  $apocopar  "veintiún mil", "un mil" → delante de MIL va UN/VEINTIÚN */
    private static function menorQueMil(int $n, bool $apocopar = false): string
    {
        if ($n === 100) {
            return 'CIEN';
        }
        $c = intdiv($n, 100);
        $resto = $n % 100;
        $texto = $c ? self::CENTENAS[$c] : '';
        if ($resto > 0) {
            if ($resto < 30) {
                $r = self::UNIDADES[$resto];
            } else {
                $r = self::DECENAS[intdiv($resto, 10)].($resto % 10 ? ' Y '.self::UNIDADES[$resto % 10] : '');
            }
            if ($apocopar) {
                $r = preg_replace(['/VEINTIUNO$/u', '/UNO$/u'], ['VEINTIÚN', 'UN'], $r);
            }
            $texto = trim($texto.' '.$r);
        }

        return $texto;
    }
}
