<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\URL;

class Factura extends Model
{
    protected $table = 'factura';

    public const UPDATED_AT = null;

    protected $attributes = ['estado' => 'PENDIENTE'];

    /** El XML firmado pesa varios KB: no viaja en los JSON (se descarga aparte). */
    protected $hidden = ['erp_xml'];

    protected $fillable = [
        'cliente_id', 'sucursal_id', 'nit_ci', 'razon_social', 'tipo', 'factura_origen_id', 'periodo',
        'importe_total', 'estado', 'erp_numero', 'erp_cuf', 'erp_url_pdf', 'erp_respuesta', 'emitida_en',
        'intentos', 'ultimo_error', 'ultimo_intento_en', 'anulada_en', 'motivo_anulacion', 'created_by',
        'tipo_documento', 'complemento', 'correo', 'medio_pago', 'documento_sector', 'codigo_excepcion', 'cafc', 'codigo_motivo_anulacion',
        'erp_xml', 'error_tipo', 'numero_cafc', 'fecha_cafc',
    ];

    /**
     * Al crear: las notas heredan del origen los datos del comprador; la de crédito va con el
     * documento sector 24 (nota de crédito-débito del SIN, para devoluciones). La de débito (cobro de
     * más por re-peso) se emite como factura de compra-venta: el SIN no tiene una nota para cobrar de
     * más. El resto toma del cliente el tipo de documento (si el NIT/CI facturado es el suyo), el
     * complemento y el correo. Lo que se indique al crear tiene prioridad.
     */
    protected static function booted(): void
    {
        static::creating(function (Factura $f) {
            if (in_array($f->tipo, ['NOTA_CREDITO', 'NOTA_DEBITO'], true)) {
                if ($f->tipo === 'NOTA_CREDITO') {
                    $f->documento_sector = 24;
                }
                if ($origen = $f->factura_origen_id ? Factura::find($f->factura_origen_id) : null) {
                    foreach (['tipo_documento', 'complemento', 'correo', 'medio_pago'] as $campo) {
                        $f->{$campo} ??= $origen->{$campo};
                    }
                }
            }
            $c = $f->cliente_id ? Cliente::find($f->cliente_id) : null;
            if ($c) {
                $doc = trim((string) $f->nit_ci);
                if (! $f->tipo_documento && $doc !== '') {
                    if ($c->nit && $doc === trim((string) $c->nit)) {
                        $f->tipo_documento = 'NIT';
                    } elseif ($c->nro_documento && $doc === trim((string) $c->nro_documento)) {
                        $f->tipo_documento = $c->tipo_documento_codigo;
                        $f->complemento ??= $c->complemento_doc ?: null;
                    }
                }
                $f->correo ??= $c->email ?: null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'periodo' => 'date', 'importe_total' => 'decimal:2', 'erp_respuesta' => 'array', 'emitida_en' => 'datetime',
            'ultimo_intento_en' => 'datetime', 'anulada_en' => 'datetime', 'intentos' => 'integer',
            'documento_sector' => 'integer', 'codigo_excepcion' => 'integer', 'codigo_motivo_anulacion' => 'integer',
            'numero_cafc' => 'integer', 'fecha_cafc' => 'datetime',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /** Dónde se cobró (NULL = de toda la empresa, ej. la agrupada del corte mensual). */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function facturaOrigen(): BelongsTo
    {
        return $this->belongsTo(Factura::class, 'factura_origen_id');
    }

    public function guias(): BelongsToMany
    {
        return $this->belongsToMany(Guia::class, 'factura_guia')->withPivot('importe');
    }

    public function detalle(): HasMany
    {
        return $this->hasMany(FacturaDetalle::class)->orderBy('nro');
    }

    /**
     * Agrega una línea. Sin descripción, al emitir se arma con la plantilla del concepto y la
     * referencia (por defecto, el número de la guía).
     */
    public function agregarLinea(string $concepto, float $importe, ?Guia $guia = null, ?string $descripcion = null, ?string $referencia = null): FacturaDetalle
    {
        $importe = round($importe, 2);

        return $this->detalle()->create([
            'nro' => (int) $this->detalle()->max('nro') + 1, 'concepto' => $concepto, 'guia_id' => $guia?->id, 'servicio_id' => $guia?->servicio_id,
            'referencia' => $referencia ?? $guia?->numero, 'descripcion' => $descripcion,
            'cantidad' => 1, 'precio_unitario' => $importe, 'descuento' => 0, 'subtotal' => $importe,
        ]);
    }

    /**
     * Las líneas a facturar. Las facturas creadas antes de tener detalle (o por un flujo que no lo
     * arma) salen de sus guías, como flete; sin guías, una sola línea por el total.
     *
     * @return list<FacturaDetalle>
     */
    public function lineas(): array
    {
        $detalle = $this->detalle()->get();
        if ($detalle->isNotEmpty()) {
            return $detalle->all();
        }
        $concepto = $this->tipo === 'NOTA_DEBITO' ? 'AJUSTE' : 'FLETE';
        $guias = $this->guias()->get(['guia.id', 'guia.numero', 'guia.servicio_id']);
        $lineas = $guias->values()->map(fn (Guia $g, int $i) => new FacturaDetalle([
            'nro' => $i + 1, 'concepto' => $concepto, 'guia_id' => $g->id, 'servicio_id' => $g->servicio_id, 'referencia' => $g->numero,
            'cantidad' => 1, 'precio_unitario' => (float) $g->pivot->importe, 'descuento' => 0, 'subtotal' => (float) $g->pivot->importe,
        ]))->all();

        return $lineas ?: [new FacturaDetalle([
            'nro' => 1, 'concepto' => $concepto, 'cantidad' => 1, 'precio_unitario' => (float) $this->importe_total, 'descuento' => 0, 'subtotal' => (float) $this->importe_total,
        ])];
    }

    /**
     * Enlace firmado (7 días) al PDF o al XML de la factura emitida, o el PDF que haya dado el
     * facturador. Null si todavía no se emitió (o si se pide el XML y no hay).
     */
    public function urlDocumento(string $formato = 'pdf'): ?string
    {
        if ($formato === 'pdf' && $this->erp_url_pdf) {
            return $this->erp_url_pdf;
        }
        if (! in_array($this->estado, ['EMITIDA', 'ANULADA'], true) || ! $this->erp_cuf || ($formato === 'xml' && ! $this->tieneXml())) {
            return null;
        }

        return URL::temporarySignedRoute('tenant.documentos.factura', now()->addDays(7), ['factura' => $this->id, 'formato' => $formato]);
    }

    /** Si tiene el XML firmado de ERPbo (sin traerlo: pesa varios KB). */
    public function tieneXml(): bool
    {
        return $this->exists && self::whereKey($this->id)->whereNotNull('erp_xml')->exists();
    }

    public function movimientosCuentaCorriente(): HasMany
    {
        return $this->hasMany(CuentaCorrienteMov::class);
    }
}
