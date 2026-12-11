<?php

namespace App\Support\Facturacion;

use App\Models\Branch;
use App\Models\Factura;
use App\Models\FacturacionConcepto;
use App\Models\FacturaDetalle;
use App\Models\TipoDocumento;
use App\Support\ParametrosEmpresa;

/**
 * Códigos del SIN de cada factura y de cada línea, a partir de la configuración de la empresa:
 *
 * - Línea: actividad, producto SIN, código de producto y unidad de medida. Se busca el concepto para
 *   el servicio de la guía, después el concepto para todos los servicios y por último los parámetros
 *   `facturacion.*` de la empresa. La descripción sale de la plantilla del concepto.
 * - Factura: sucursal y punto de venta del SIN (los de la sucursal donde se cobró; sin sucursal, los
 *   de la casa matriz), tipo de documento del comprador y método de pago.
 *
 * `faltantes()` dice qué falta configurar para poder emitir una factura.
 */
class CodigosSin
{
    /** Conceptos que se facturan y su descripción por defecto (`{referencia}`: número de guía o código de cupón). */
    public const CONCEPTOS = [
        'FLETE' => ['nombre' => 'Flete (servicio de envío)', 'plantilla' => 'SERVICIO DE ENVIO GUIA {referencia}'],
        'ALMACENAJE' => ['nombre' => 'Almacenaje', 'plantilla' => 'ALMACENAJE GUIA {referencia}'],
        'CAMBIO_ENTREGA' => ['nombre' => 'Cambio de entrega pedido por el destinatario', 'plantilla' => 'CAMBIO DE ENTREGA GUIA {referencia}'],
        'VENTA_CUPON' => ['nombre' => 'Venta de cupones prepagados', 'plantilla' => 'VENTA DE CUPON {referencia}'],
        'AJUSTE' => ['nombre' => 'Ajuste por re-peso', 'plantilla' => 'AJUSTE POR RE-PESO GUIA {referencia}'],
    ];

    /**
     * Medio de pago → método de pago del SIN (catálogo de ERPbo): efectivo 1, tarjeta 2, vales 4,
     * otros 5, pago posterior 6, transferencia 7. El QR es una transferencia interbancaria.
     */
    public const METODOS_PAGO = ['EFECTIVO' => 1, 'TARJETA' => 2, 'CUPON' => 4, 'CREDITO' => 6, 'QR' => 7, 'TRANSFERENCIA' => 7];

    public const METODO_PAGO_OTROS = 5;

    /**
     * Comprador que no da sus datos: el SIN pide el código especial 99002 "CONTROL TRIBUTARIO", como
     * NIT y con código de excepción 1 (ERPbo rechaza "S/N" y "SIN NOMBRE"; probado en su entorno de pruebas).
     */
    public const SIN_DATOS = ['documento' => '99002', 'nombre' => 'CONTROL TRIBUTARIO', 'tipo_documento' => 5, 'codigo_excepcion' => 1];

    /** Factura a consumidor final sin datos (sin NIT/CI o con 0). */
    public static function sinDatos(Factura $f): bool
    {
        return in_array(trim((string) $f->nit_ci), ['', '0'], true);
    }

    /** El correo de la factura: el del comprador o, si no dio, el de la empresa (ERPbo lo exige siempre). */
    public static function correo(Factura $f): ?string
    {
        return ($f->correo ?: ParametrosEmpresa::valor('datos', 'email')) ?: null;
    }

    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    /** @return array{actividad: ?string, codigo_producto_sin: ?int, codigo_producto: string, unidad_medida: int, plantilla: string} */
    public function linea(string $concepto, ?int $servicioId): array
    {
        $clave = $concepto.'|'.($servicioId ?? 0);
        if (isset($this->cache[$clave])) {
            return $this->cache[$clave];
        }
        $filas = FacturacionConcepto::where('concepto', $concepto)
            ->where(fn ($q) => $q->whereNull('servicio_id')->when($servicioId, fn ($q) => $q->orWhere('servicio_id', $servicioId)))
            ->get()->sortByDesc(fn ($f) => $f->servicio_id !== null)->values();
        $de = fn (string $campo) => $filas->first(fn ($f) => filled($f->{$campo}))?->{$campo};

        return $this->cache[$clave] = [
            'actividad' => $de('actividad') ?? ParametrosEmpresa::valor('facturacion', 'actividad'),
            'codigo_producto_sin' => ($c = $de('codigo_producto_sin') ?? ParametrosEmpresa::valor('facturacion', 'codigo_producto_sin')) ? (int) $c : null,
            'codigo_producto' => $de('codigo_producto') ?? $concepto,
            'unidad_medida' => (int) ($de('unidad_medida') ?? ParametrosEmpresa::valor('facturacion', 'unidad_medida')),
            'plantilla' => $de('descripcion') ?? (self::CONCEPTOS[$concepto]['plantilla'] ?? $concepto.' {referencia}'),
        ];
    }

    public function descripcion(FacturaDetalle $l): string
    {
        if (filled($l->descripcion)) {
            return $l->descripcion;
        }
        $texto = str_replace('{referencia}', (string) $l->referencia, $this->linea($l->concepto, $l->servicio_id)['plantilla']);

        return mb_substr(trim(preg_replace('/\s+/', ' ', $texto)), 0, 500);
    }

    /** @return array{sucursal: ?int, punto_venta: ?int, nombre: string} */
    public function puntoDeVenta(Factura $f): array
    {
        $b = $f->sucursal_id ? Branch::find($f->sucursal_id) : null;
        if ($b) {
            return ['sucursal' => $b->sin_codigo_sucursal, 'punto_venta' => $b->sin_codigo_sucursal === null ? null : (int) ($b->sin_punto_venta ?? 0), 'nombre' => $b->name];
        }

        return [
            'sucursal' => (int) ParametrosEmpresa::valor('facturacion', 'sucursal_matriz'),
            'punto_venta' => (int) ParametrosEmpresa::valor('facturacion', 'punto_venta_matriz'), 'nombre' => 'casa matriz',
        ];
    }

    /** Código del tipo de documento del comprador en el SIN; sin tipo conocido: NIT si parece uno, si no CI. */
    public function tipoDocumento(Factura $f): int
    {
        if ($f->tipo_documento && ($codigo = TipoDocumento::whereKey($f->tipo_documento)->value('codigo_sin'))) {
            return (int) $codigo;
        }

        return preg_match('/^\d{9,}$/', (string) $f->nit_ci) ? 5 : 1;
    }

    public function metodoPago(Factura $f): int
    {
        return self::METODOS_PAGO[$f->medio_pago] ?? self::METODO_PAGO_OTROS;
    }

    /** @return list<string> qué falta configurar para emitir esta factura (vacío = se puede) */
    public function faltantes(Factura $f): array
    {
        $faltan = [];
        if (! self::correo($f)) {
            $faltan[] = 'Falta el correo de la empresa (Empresa → Datos): ERPbo exige un correo en cada factura y se usa cuando el comprador no da el suyo.';
        }
        $pv = $this->puntoDeVenta($f);
        if ($pv['sucursal'] === null) {
            $faltan[] = "La sucursal {$pv['nombre']} no tiene su código de sucursal del SIN.";
        }
        foreach ($f->lineas() as $l) {
            $c = $this->linea($l->concepto, $l->servicio_id);
            $nombre = self::CONCEPTOS[$l->concepto]['nombre'] ?? $l->concepto;
            if (! $c['actividad']) {
                $faltan[] = "Falta la actividad económica del SIN ({$nombre}).";
            }
            if (! $c['codigo_producto_sin']) {
                $faltan[] = "Falta el código de producto del SIN ({$nombre}).";
            }
        }

        return array_values(array_unique($faltan));
    }
}
