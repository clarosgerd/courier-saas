<?php

namespace App\Livewire\StageBack\Auth;

use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Sesion real de PHP contra el guard super_admin_web -- no el token sanctum que usa la API. */
#[Layout('components.layouts.stageback-guest')]
class Login extends Component
{
    public string $email = '';

    public string $password = '';

    public ?string $error = null;

    public function login(): void
    {
        $this->error = null;

        if (! Auth::guard('super_admin_web')->attempt(['email' => $this->email, 'password' => $this->password])) {
            $this->error = 'Credenciales incorrectas.';

            return;
        }

        session()->regenerate();

        $this->redirect(route('stageback.empresas.index'), navigate: false);
    }

    public function render()
    {
        return view('livewire.stage-back.auth.login');
    }
}
