<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Permisos\CatalogoPermisos;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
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
 * @property string|null $version_app Versión de la app móvil con la que entró (NexsolCargo Messenger)
 * @property Carbon|null $version_app_en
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
        'cliente' => 'Cliente: usuario del portal StageCLI.',
    ];

    /** Admin por su rol principal o por uno adicional. */
    public function isAdmin(): bool
    {
        return in_array('admin', $this->codigosRol(), true);
    }

    /** @var list<string>|null permisos de sus roles, cacheados en la instancia (una consulta por request) */
    private ?array $permisosCache = null;

    /** @var list<string>|null */
    private ?array $codigosRolCache = null;

    /**
     * ADM-04: roles ADICIONALES (suman permisos). El principal sigue en `role` y define quién es
     * (mensajero, comercio…) para la lógica que depende de eso.
     */
    public function rolesAdicionales(): BelongsToMany
    {
        // `sucursal_id` NULL = vale en todas; si no, solo en esa sucursal (roles por sucursal).
        return $this->belongsToMany(Rol::class, 'rol_user')->withPivot('id', 'sucursal_id');
    }

    /** @return list<string> el principal y los adicionales */
    public function codigosRol(): array
    {
        return $this->codigosRolCache ??= array_values(array_unique([
            $this->role, ...DB::table('rol_user')->join('rol', 'rol.id', '=', 'rol_user.rol_id')->where('rol_user.user_id', $this->id)->pluck('rol.codigo')->all(),
        ]));
    }

    /** Usuarios que tienen alguno de esos roles, como principal o adicional. */
    public function scopeConRol(Builder $query, string|array $codigos): Builder
    {
        $codigos = (array) $codigos;

        return $query->where(fn ($q) => $q->whereIn('role', $codigos)
            ->orWhereHas('rolesAdicionales', fn ($r) => $r->whereIn('codigo', $codigos)));
    }

    /**
     * ADM-04: permisos efectivos = unión de los de todos sus roles. El admin (principal o adicional)
     * tiene todos los de la empresa (no se editan: así nunca queda una empresa sin quien la administre).
     *
     * @return list<string>
     */
    public function permisos(): array
    {
        if ($this->permisosCache === null) {
            $this->permisosCache = $this->isAdmin()
                ? CatalogoPermisos::deAdmin()
                : DB::table('rol_permiso')->join('rol', 'rol.id', '=', 'rol_permiso.rol_id')
                    ->whereIn('rol.codigo', $this->codigosRol())->distinct()->orderBy('permiso')->pluck('permiso')->all();
        }

        return $this->permisosCache;
    }

    /**
     * Permisos en UNA sucursal: los del rol principal y los adicionales sin sucursal (valen en todas)
     * más los adicionales de esa sucursal. `permisos()` es "en alguna sucursal".
     *
     * @return list<string>
     */
    public function permisosEn(int $sucursalId): array
    {
        if ($this->isAdmin()) {
            return CatalogoPermisos::deAdmin();
        }
        $roles = DB::table('rol_user')->join('rol', 'rol.id', '=', 'rol_user.rol_id')->where('rol_user.user_id', $this->id)
            ->where(fn ($q) => $q->whereNull('rol_user.sucursal_id')->orWhere('rol_user.sucursal_id', $sucursalId))
            ->pluck('rol.codigo')->push($this->role)->unique()->all();

        return DB::table('rol_permiso')->join('rol', 'rol.id', '=', 'rol_permiso.rol_id')
            ->whereIn('rol.codigo', $roles)->distinct()->orderBy('permiso')->pluck('permiso')->all();
    }

    public function tienePermisoEn(int $sucursalId, string ...$permisos): bool
    {
        return (bool) array_intersect($permisos, $this->permisosEn($sucursalId));
    }

    /**
     * Los permisos que tiene solo en algunas sucursales (por roles adicionales limitados), con
     * esas sucursales. Los que no están acá valen en todas (o no los tiene).
     *
     * @return array<string, list<int>>
     */
    public function permisosLimitados(): array
    {
        if ($this->isAdmin()) {
            return [];
        }
        $filas = DB::table('rol_user')->join('rol', 'rol.id', '=', 'rol_user.rol_id')
            ->join('rol_permiso', 'rol_permiso.rol_id', '=', 'rol.id')
            ->where('rol_user.user_id', $this->id)->whereNotNull('rol_user.sucursal_id')
            ->get(['rol_permiso.permiso', 'rol_user.sucursal_id']);
        $globales = DB::table('rol_permiso')->join('rol', 'rol.id', '=', 'rol_permiso.rol_id')
            ->where(fn ($q) => $q->where('rol.codigo', $this->role)->orWhereIn('rol.id', DB::table('rol_user')
                ->where('user_id', $this->id)->whereNull('sucursal_id')->select('rol_id')))
            ->pluck('rol_permiso.permiso')->flip();

        return $filas->reject(fn ($f) => isset($globales[$f->permiso]))->groupBy('permiso')
            ->map(fn ($g) => $g->pluck('sucursal_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all())
            ->sortKeys()->all();
    }

    /**
     * En qué sucursales tiene el permiso: null = en todas (admin, rol principal o adicional sin
     * sucursal); si no, la lista de sucursales de sus roles adicionales limitados que lo dan.
     *
     * @return list<int>|null
     */
    public function sucursalesConPermiso(string $permiso): ?array
    {
        if ($this->isAdmin()) {
            return null;
        }
        $filas = DB::table('rol_permiso')->join('rol', 'rol.id', '=', 'rol_permiso.rol_id')->where('rol_permiso.permiso', $permiso)
            ->leftJoin('rol_user', fn ($j) => $j->on('rol_user.rol_id', '=', 'rol.id')->where('rol_user.user_id', $this->id))
            ->where(fn ($q) => $q->where('rol.codigo', $this->role)->orWhereNotNull('rol_user.id'))
            ->get(['rol.codigo', 'rol_user.id as asignacion', 'rol_user.sucursal_id']);
        if ($filas->contains(fn ($f) => $f->codigo === $this->role || ($f->asignacion && $f->sucursal_id === null))) {
            return null;
        }

        return $filas->pluck('sucursal_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Después de cambiarle los roles en este mismo request. */
    public function olvidarPermisos(): void
    {
        $this->permisosCache = null;
        $this->codigosRolCache = null;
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
            'version_app_en' => 'datetime',
            // Nunca en texto plano -- firman los webhooks de Shopify/WooCommerce (T67).
            'shopify_webhook_secret' => 'encrypted',
            'woocommerce_webhook_secret' => 'encrypted',
        ];
    }
}
