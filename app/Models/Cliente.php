<?php

namespace App\Models;

use App\Support\ParametrosEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Equivalente a `cliente` de STAGE_CARGO_modelo_v5.sql (sección 5), sin
 * `tenant_id` (DB-por-tenant). El alta automática/manual de la tabla
 * `fn_cliente_alta()` del .sql no se migra como trigger de Postgres -- el
 * .sql la resuelve contra una tabla `parametro` que todavía no existe en este
 * proyecto (es de la fase "Empresa y organización", no planificada todavía),
 * así que se implementa acá con la regla por defecto que el .sql documenta
 * cuando no hay override: NATURAL por WEB/CALLCENTER se activa solo;
 * CORPORATIVO por WEB/CALLCENTER queda PENDIENTE para revisión manual;
 * MOSTRADOR/ADMIN siempre se activa (ya lo dio de alta personal de la
 * empresa). Si en el futuro se agrega `parametro`, esta regla se reemplaza.
 */
class Cliente extends Model
{
    use LogsActivity, SoftDeletes;

    protected $table = 'cliente';

    // Igual que Shipment::$attributes (ver su comentario) -- sin esto, un
    // Cliente::create() sin 'estado'/'canal_alta' explícitos los deja en NULL
    // en memoria y el hook de abajo (que lee $cliente->estado) nunca dispara.
    // Bug real encontrado con el test de alta automática de esta misma fase.
    protected $attributes = [
        'tipo_persona' => 'NATURAL',
        'modalidad_pago' => 'PREPAGO',
        'estado' => 'PENDIENTE',
        'canal_alta' => 'WEB',
    ];

    protected $fillable = [
        'user_id', 'codigo', 'tipo_persona', 'nombre', 'razon_social',
        'tipo_documento_codigo', 'nro_documento', 'complemento_doc', 'nit',
        'email', 'celular', 'tipo_cliente_id', 'tarifario_id', 'sucursal_id', 'modalidad_pago',
        'limite_credito', 'dias_credito', 'expedidor_conocido', 'expedidor_conocido_vence',
        'estado', 'canal_alta', 'aprobado_por', 'aprobado_en', 'motivo_rechazo',
        'preferencias_notificacion',
    ];

    protected function casts(): array
    {
        return [
            'limite_credito' => 'decimal:2',
            'preferencias_notificacion' => 'array',
            'dias_credito' => 'integer',
            'expedidor_conocido' => 'boolean',
            'expedidor_conocido_vence' => 'date',
            'aprobado_en' => 'datetime',
        ];
    }

    /** Sucursal que lo atiende (su cuenta corriente es de esa sucursal); NULL = de toda la empresa. */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    protected static function booted(): void
    {
        static::creating(function (Cliente $cliente) {
            if ($cliente->estado !== 'PENDIENTE') {
                return;
            }

            if (in_array($cliente->canal_alta, ['MOSTRADOR', 'ADMIN'], true)) {
                $cliente->estado = 'ACTIVO';
                $cliente->aprobado_por ??= Auth::id();
                $cliente->aprobado_en ??= now();

                return;
            }

            // Altas del propio cliente (StageCLI) o del call center: según ADM-02 (por defecto, persona
            // automática y corporativo con aprobación).
            $alta = ParametrosEmpresa::valor('clientes', $cliente->tipo_persona === 'NATURAL' ? 'alta_persona' : 'alta_corporativo');
            if ($alta === 'automatica') {
                $cliente->estado = 'ACTIVO';
                $cliente->aprobado_en ??= now();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tipoDocumento(): BelongsTo
    {
        return $this->belongsTo(TipoDocumento::class, 'tipo_documento_codigo', 'codigo');
    }

    public function tipoCliente(): BelongsTo
    {
        return $this->belongsTo(TipoCliente::class);
    }

    public function tarifario(): BelongsTo
    {
        return $this->belongsTo(Tarifario::class);
    }

    public function aprobadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_por');
    }

    public function clienteUsuarios(): HasMany
    {
        return $this->hasMany(ClienteUsuario::class);
    }

    public function contactos(): HasMany
    {
        return $this->hasMany(Contacto::class);
    }

    public function direcciones(): HasMany
    {
        return $this->hasMany(Direccion::class);
    }

    // StageADMIN · ADM-10 (ficha del cliente).

    public function ventanasRecojo(): HasMany
    {
        return $this->hasMany(VentanaRecojo::class);
    }

    public function guias(): HasMany
    {
        return $this->hasMany(Guia::class);
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(CuentaCorrienteMov::class);
    }

    public function reclamos(): HasMany
    {
        return $this->hasMany(Reclamo::class);
    }
}
