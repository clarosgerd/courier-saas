<?php

namespace App\Livewire\Empresa;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Login web del panel de la empresa ({empresa}.courier-saas.test/login). Guard `web` (sesión) contra
 * `users` de la BD de ESTA empresa -- tenancy ya está inicializada por la ruta. Por ahora solo entra
 * el rol `admin`: mensajeros/comercios usan sus apps y la API, no este panel.
 */
#[Layout('components.layouts.empresa-guest')]
class Login extends Component
{
    public string $email = '';

    public string $password = '';

    public ?string $error = null;

    public function login(): void
    {
        $this->error = null;
        $clave = 'login-empresa:'.tenant('id').':'.Str::lower($this->email).':'.request()->ip();

        if (RateLimiter::tooManyAttempts($clave, 5)) {
            $this->error = 'Demasiados intentos. Probá de nuevo en '.RateLimiter::availableIn($clave).' segundos.';

            return;
        }

        $credenciales = ['email' => Str::lower(trim($this->email)), 'password' => $this->password, 'role' => 'admin', 'is_active' => true];
        if (! Auth::guard('web')->attempt($credenciales)) {
            RateLimiter::hit($clave, 60);
            $this->error = 'Credenciales incorrectas.';

            return;
        }

        RateLimiter::clear($clave);
        session()->regenerate();

        $this->redirect(Auth::guard('web')->user()->debe_cambiar_password ? route('empresa.password') : route('empresa.panel'));
    }

    public function render()
    {
        return view('livewire.empresa.login');
    }
}
