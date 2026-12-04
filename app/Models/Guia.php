<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Equivalente a `guia` del .sql (sección 8) -- reemplaza a `Shipment` (fase 2
 * del plan de migración a STAGE-CARGO). `id` es UUID a propósito (ver la
 * migración que crea esta tabla); `numero`/`digito_verif` se reservan solos
 * si no se pasan (RangoNumeracion::reservarNumero), igual que el .sql deja
 * ese trabajo a `rango_numeracion`.
 */
class Guia extends Model
{
    use HasUuids, LogsActivity, SoftDeletes;

    protected $table = 'guia';

    protected $attributes = [
        'tipo' => 'COURRIER',
        'canal' => 'WEB',
        'estado' => 'PRE',
        'total_piezas' => 0,
        'importe_flete' => 0,
        'importe_recargos' => 0,
        'asegurado' => false,
        'importe_seguro' => 0,
        'importe_total' => 0,
        'valor_declarado' => 0,
        'monto_cod' => 0,
        'tarifa_confirmada' => false,
        'permite_cambios_destinatario' => true,
        'es_retorno' => false,
        'intentos_entrega' => 0,
    ];

    protected $fillable = [
        'numero', 'digito_verif', 'tipo', 'canal', 'estado', 'modo_transporte',
        'cliente_id', 'cliente_usuario_id', 'direccion_recojo_id', 'contacto_destino_id', 'direccion_entrega_id',
        'remitente', 'destinatario', 'punto_entrega', 'zona_entrega_id',
        'servicio_id', 'sucursal_origen_id', 'sucursal_destino_id', 'ciudad_origen_id', 'ciudad_destino_id', 'distancia_km',
        'descripcion', 'tipo_carga', 'total_piezas', 'peso_real_kg', 'peso_volumetrico_kg', 'peso_tarifable_kg',
        'modalidad_pago', 'importe_flete', 'importe_recargos', 'asegurado', 'importe_seguro', 'importe_total',
        'valor_declarado', 'monto_cod', 'tarifa_confirmada', 'codigo_ruteo',
        'ventana_solicitada_desde', 'ventana_solicitada_hasta', 'ventana_desde', 'ventana_hasta',
        'permite_cambios_destinatario', 'sucursal_retiro_id', 'guia_original_id', 'es_retorno',
        'fecha_estimada', 'asistida', 'aviso_remitente', 'firma_conformidad_url', 'conformidad_en', 'retenida_en', 'retenida_motivo', 'retenida_por', 'intentos_entrega', 'entregada_en', 'anulada_motivo', 'awb_prefijo', 'created_by', 'instrucciones_manejo',
        // Fase 2b -- no están en el .sql original (ver la migración que los agrega).
        'courier_id', 'manifest_id', 'settlement_id', 'external_platform', 'external_order_id',
        'label_path', 'label_generated_at',
        // StageCLI · pre-guía del cliente.
        'medio_pago_previsto', 'imprime_mensajero', 'nota_recojo', 'factura_datos',
    ];

    protected function casts(): array
    {
        return [
            'remitente' => 'array',
            'instrucciones_manejo' => 'array',
            'destinatario' => 'array',
            'distancia_km' => 'decimal:2',
            'peso_real_kg' => 'decimal:2',
            'peso_volumetrico_kg' => 'decimal:2',
            'peso_tarifable_kg' => 'decimal:2',
            'importe_flete' => 'decimal:2',
            'importe_recargos' => 'decimal:2',
            'asegurado' => 'boolean',
            'importe_seguro' => 'decimal:2',
            'importe_total' => 'decimal:2',
            'valor_declarado' => 'decimal:2',
            'monto_cod' => 'decimal:2',
            'tarifa_confirmada' => 'boolean',
            'ventana_solicitada_desde' => 'datetime',
            'ventana_solicitada_hasta' => 'datetime',
            'ventana_desde' => 'datetime',
            'ventana_hasta' => 'datetime',
            'permite_cambios_destinatario' => 'boolean',
            'imprime_mensajero' => 'boolean',
            'factura_datos' => 'array',
            'es_retorno' => 'boolean',
            'fecha_estimada' => 'date',
            'entregada_en' => 'datetime',
            'label_generated_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    protected static function booted(): void
    {
        static::creating(function (Guia $guia) {
            if (! $guia->numero) {
                // rango_numeracion.tipo (GUIA/AWB/CONTENEDOR/MANIFIESTO) no es lo mismo
                // que guia.tipo (COURRIER/AWB) -- numeran cosas distintas, solo
                // coinciden en el valor 'AWB'. Bug real encontrado con el smoke test
                // de esta misma fase (CHECK de rango_numeracion rechazaba 'COURRIER').
                $tipoRango = match ($guia->tipo) {
                    'AWB' => 'AWB', 'BOX' => 'BOX', default => 'GUIA'
                };
                $guia->numero = RangoNumeracion::reservarNumero($tipoRango, $guia->sucursal_origen_id);
            }
            $guia->digito_verif ??= $guia->numero % 7;
            $guia->created_by ??= Auth::id();
        });

        // Mismo criterio que Shipment::booted() (fase 2b): invariante que tiene que
        // valer sin importar quién llame al update(), no solo cuando pasa por
        // RecordGuiaEventoAction.
        static::updating(function (Guia $guia) {
            if ($guia->isDirty('estado') && $guia->estado === 'ENT' && ! $guia->entregada_en) {
                $guia->entregada_en = now();
            }
        });
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function clienteUsuario(): BelongsTo
    {
        return $this->belongsTo(ClienteUsuario::class);
    }

    public function direccionRecojo(): BelongsTo
    {
        return $this->belongsTo(Direccion::class, 'direccion_recojo_id');
    }

    public function contactoDestino(): BelongsTo
    {
        return $this->belongsTo(Contacto::class, 'contacto_destino_id');
    }

    public function direccionEntrega(): BelongsTo
    {
        return $this->belongsTo(Direccion::class, 'direccion_entrega_id');
    }

    public function sucursalOrigen(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_origen_id');
    }

    public function sucursalDestino(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_destino_id');
    }

    public function sucursalRetiro(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_retiro_id');
    }

    public function ciudadOrigen(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class, 'ciudad_origen_id');
    }

    public function ciudadDestino(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class, 'ciudad_destino_id');
    }

    public function estadoTracking(): BelongsTo
    {
        return $this->belongsTo(EstadoTracking::class, 'estado', 'codigo');
    }

    public function guiaOriginal(): BelongsTo
    {
        return $this->belongsTo(Guia::class, 'guia_original_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_id');
    }

    public function manifest(): BelongsTo
    {
        return $this->belongsTo(Manifest::class);
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class);
    }

    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Servicio::class);
    }

    public function piezas(): HasMany
    {
        return $this->hasMany(Pieza::class)->orderBy('nro_pieza');
    }

    public function cargos(): HasMany
    {
        return $this->hasMany(GuiaCargo::class);
    }

    public function seguro(): HasOne
    {
        return $this->hasOne(GuiaSeguro::class);
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(EventoTracking::class)->oldest('ocurrido_en');
    }

    public function solicitudesRecojo(): BelongsToMany
    {
        return $this->belongsToMany(SolicitudRecojo::class, 'solicitud_recojo_guia', 'guia_id', 'solicitud_id');
    }

    public function tareas(): HasMany
    {
        return $this->hasMany(Tarea::class);
    }

    public function tramos(): HasMany
    {
        return $this->hasMany(GuiaTramo::class)->orderBy('orden');
    }

    public function enlacesDestinatario(): HasMany
    {
        return $this->hasMany(EnlaceDestinatario::class);
    }

    public function solicitudesCambioEntrega(): HasMany
    {
        return $this->hasMany(SolicitudCambioEntrega::class);
    }

    public function excepciones(): HasMany
    {
        return $this->hasMany(Excepcion::class);
    }

    public function reclamos(): HasMany
    {
        return $this->hasMany(Reclamo::class);
    }

    public function ajustes(): HasMany
    {
        return $this->hasMany(AjusteGuia::class);
    }

    public function custodias(): HasMany
    {
        return $this->hasMany(Custodia::class);
    }

    public function vueloReservas(): HasMany
    {
        return $this->hasMany(VueloReserva::class);
    }

    public function inspeccionesSeguridad(): HasMany
    {
        return $this->hasMany(InspeccionSeguridad::class);
    }

    /**
     * fn_confirmar_preguia() real de Postgres (fase 5) -- junta esta guía a
     * una solicitud_recojo existente que cubra la ventana pedida, o crea una
     * nueva, y pasa la guía a RAS. Solo tiene sentido si `direccion_recojo_id`
     * está seteado (si no, no hay nada que hacer y devuelve null). Conectado
     * a `CreateGuiaAction` (wiring de aplicación posterior a la fase 10, vía
     * `MerchantController::storeShipment`) -- la función hace su propio
     * `UPDATE guia`/`INSERT evento_tracking` por SQL directo, nada de eso
     * pasa por Eloquent, así que el caller SIEMPRE tiene que refrescar la
     * guía después de llamar esto si necesita ver `estado` actualizado.
     */
    public function confirmarPreguia(\DateTimeInterface $ventanaDesde, \DateTimeInterface $ventanaHasta): ?int
    {
        return DB::selectOne('select fn_confirmar_preguia(?, ?, ?) as id', [$this->id, $ventanaDesde, $ventanaHasta])->id;
    }
}
