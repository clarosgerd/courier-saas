<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Permisos\CatalogoPermisos;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Scramble (T08) no infiere las propiedades desde el atributo PHP #[Fillable] de
 * abajo (si infiere bien el `protected $fillable = [...]` clasico que usan
 * Shipment/Settlement/Rate/SuperAdmin) -- sin este docblock, el contrato OpenAPI
 * documentaba el `user` de /login y /me como objeto generico sin propiedades.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string $role
 * @property bool $is_active
 * @property bool $debe_cambiar_password
 * @property Carbon|null $last_login_at
 * @property string|null $webhook_url
 * @property string|null $webhook_token
 * @property string|null $shopify_webhook_secret
 * @property string|null $woocommerce_webhook_secret
 * @property string|null $pickup_city
 * @property string|null $pickup_address
 */
#[Fillable([
    'name', 'email', 'phone', 'password', 'debe_cambiar_password', 'role', 'is_active', 'webhook_url',
    'webhook_token', 'shopify_webhook_secret', 'woocommerce_webhook_secret', 'pickup_city', 'pickup_address',
    'tipo_documento', 'nro_documento', 'codigo_interno', 'estado_personal',
])]
#[Hidden(['password', 'remember_token', 'shopify_webhook_secret', 'woocommerce_webhook_secret'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, LogsActivity, Notifiable;

    /** Roles de la empresa (enum `users.role`) con su descripción -- los lista StageADMIN al invitar. */
    public const ROLES = [
        'admin' => 'Administrador: configura la empresa, usuarios, sucursales, servicios y tarifas.',
        'operador' => 'Operador: crea guías y atiende a clientes.',
        'despachador' => 'Despachador: arma manifiestos, despacha y recibe carga.',
        'cajero' => 'Cajero: cobros, arqueos y liquidaciones.',
        'mensajero' => 'Mensajero: recojos y entregas desde la app.',
        'merchant' => 'Cliente e-commerce: carga sus envíos por portal o API.',
    ];

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** @var list<string>|null permisos del rol, cacheados en la instancia (una consulta por request) */
    private ?array $permisosCache = null;

    /**
     * ADM-04: permisos efectivos del rol del usuario. El admin tiene todos los de la empresa
     * (no se editan: así nunca queda una empresa sin quien la administre).
     *
     * @return list<string>
     */
    public function permisos(): array
    {
        if ($this->permisosCache === null) {
            $this->permisosCache = $this->role === 'admin'
                ? CatalogoPermisos::deAdmin()
                : DB::table('rol_permiso')->join('rol', 'rol.id', '=', 'rol_permiso.rol_id')
                    ->where('rol.codigo', $this->role)->orderBy('permiso')->pluck('permiso')->all();
        }

        return $this->permisosCache;
    }

    public function tienePermiso(string ...$permisos): bool
    {
        return (bool) array_intersect($permisos, $this->permisos());
    }

    public function dispositivos(): HasMany
    {
        return $this->hasMany(Dispositivo::class);
    }

    /** ADM-05/06: vehículos que usó o usa (un solo vehículo a la vez). */
    public function asignacionesVehiculo(): HasMany
    {
        return $this->hasMany(VehiculoAsignacion::class)->orderByDesc('desde');
    }

    public function jornadas(): HasMany
    {
        return $this->hasMany(Jornada::class);
    }

    public function calificaciones(): HasMany
    {
        return $this->hasMany(Calificacion::class);
    }

    /** ADM-05: zonas de reparto habituales. */
    public function zonas(): BelongsToMany
    {
        return $this->belongsToMany(ZonaReparto::class, 'user_zona', 'user_id', 'zona_id');
    }

    /** Sucursales asignadas (ADM-04); sin ninguna = trabaja en todas. */
    public function sucursales(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class);
    }

    // password nunca se loguea (ni hasheada) -- no hace falta ver el valor para
    // auditar "se cambio la contraseña", alcanza con que el evento quede
    // registrado (logFillable ya lo hace via el evento "updated").
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logExcept(['password'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'debe_cambiar_password' => 'boolean',
            'last_login_at' => 'datetime',
            // Nunca en texto plano -- firman los webhooks de Shopify/WooCommerce (T67).
            'shopify_webhook_secret' => 'encrypted',
            'woocommerce_webhook_secret' => 'encrypted',
        ];
    }
}
