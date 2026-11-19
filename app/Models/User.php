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
 * @property string|null $webhook_url
 */
#[Fillable(['name', 'email', 'phone', 'password', 'role', 'is_active', 'webhook_url'])]
#[Hidden(['password', 'remember_token'])]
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
        ];
    }
}
