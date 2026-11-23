<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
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
])]
#[Hidden(['password', 'remember_token', 'shopify_webhook_secret', 'woocommerce_webhook_secret'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, LogsActivity, Notifiable;

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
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
            // Nunca en texto plano -- firman los webhooks de Shopify/WooCommerce (T67).
            'shopify_webhook_secret' => 'encrypted',
            'woocommerce_webhook_secret' => 'encrypted',
        ];
    }
}
