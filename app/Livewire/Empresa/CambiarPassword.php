<?php

namespace App\Livewire\Empresa;

use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Obligatorio después de entrar con la contraseña temporal; también disponible desde el panel. */
#[Layout('components.layouts.empresa-guest')]
class CambiarPassword extends Component
{
    public string $actual = '';

    public string $nueva = '';

    public string $nueva_confirmation = '';

    public function guardar(): void
    {
        $this->validate([
            'actual' => ['required', 'current_password:web'],
            'nueva' => ['required', 'confirmed', 'different:actual', Password::min(10)->letters()->numbers()],
        ], [
            'actual.current_password' => 'La contraseña actual no es correcta.',
            'nueva.different' => 'La nueva contraseña tiene que ser distinta de la actual.',
        ], ['actual' => 'contraseña actual', 'nueva' => 'nueva contraseña']);

        $usuario = Auth::guard('web')->user();
        $usuario->update(['password' => $this->nueva, 'debe_cambiar_password' => false]);
        session()->regenerate();
        session()->flash('estado', 'Contraseña actualizada.');

        $this->redirect(route('empresa.panel'));
    }

    public function render()
    {
        return view('livewire.empresa.cambiar-password', [
            'obligatorio' => (bool) Auth::guard('web')->user()->debe_cambiar_password,
        ]);
    }
}
