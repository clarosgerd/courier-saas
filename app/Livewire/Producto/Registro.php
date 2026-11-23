<?php

namespace App\Livewire\Producto;

use App\Actions\CrearEmpresaAction;
use App\Mail\SolicitudRecibida;
use App\Models\Plan;
use App\Models\SolicitudEmpresa;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Registro de autoservicio de una empresa courier (courier-saas.test/registro). Solo guarda una
 * `SolicitudEmpresa` pendiente -- nada de BD de tenant acá, eso lo hace la aprobación en StageBACK.
 *
 * Anti-abuso mínimo para un formulario público: honeypot (`website`, invisible para humanos) y
 * 5 envíos por hora por IP.
 */
#[Layout('components.layouts.producto')]
class Registro extends Component
{
    public string $nombreEmpresa = '';

    public string $slug = '';

    public string $contactoNombre = '';

    public string $email = '';

    public string $telefono = '';

    public string $ciudad = '';

    public string $mensaje = '';

    public string $website = '';

    /** Opcional: el que viene de la landing (?plan=) o el que elija acá. El super admin lo confirma al aprobar. */
    #[Url(as: 'plan')]
    public ?int $planId = null;

    public bool $slugEditado = false;

    public bool $enviada = false;

    public function updatedNombreEmpresa(string $valor): void
    {
        if (! $this->slugEditado) {
            $this->slug = Str::limit(Str::slug($valor), 50, '');
        }
    }

    public function updatedSlug(): void
    {
        $this->slugEditado = true;
    }

    public function enviar(): void
    {
        if ($this->website !== '') {
            // Bot: se le muestra el mismo "gracias" que a un humano, sin guardar nada.
            $this->enviada = true;

            return;
        }

        $clave = 'registro-empresa:'.request()->ip();
        if (RateLimiter::tooManyAttempts($clave, 5)) {
            $this->addError('nombreEmpresa', 'Demasiadas solicitudes desde esta conexión, probá de nuevo en una hora.');

            return;
        }

        $this->slug = Str::lower(trim($this->slug));
        $this->validate();
        RateLimiter::hit($clave, 3600);

        $solicitud = SolicitudEmpresa::create([
            'nombre_empresa' => trim($this->nombreEmpresa),
            'slug' => $this->slug,
            'contacto_nombre' => trim($this->contactoNombre),
            'email' => Str::lower(trim($this->email)),
            'telefono' => trim($this->telefono) ?: null,
            'ciudad' => trim($this->ciudad) ?: null,
            'mensaje' => trim($this->mensaje) ?: null,
            'plan_id' => $this->planId,
            'ip' => request()->ip(),
        ]);

        // El acuse es cortesía: si el correo falla, la solicitud ya quedó guardada igual.
        try {
            Mail::to($solicitud->email)->send(new SolicitudRecibida($solicitud));
        } catch (\Throwable $e) {
            report($e);
        }

        $this->enviada = true;
    }

    protected function rules(): array
    {
        $empresa = CrearEmpresaAction::rules();

        return [
            'nombreEmpresa' => $empresa['name'],
            // Mismas reglas que el alta real + que no haya otra solicitud pendiente con el mismo subdominio.
            'slug' => [...$empresa['slug'], Rule::unique('solicitudes_empresa', 'slug')->where('estado', 'pendiente')],
            'contactoNombre' => $empresa['admin_nombre'],
            'email' => $empresa['admin_email'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'ciudad' => ['nullable', 'string', 'max:100'],
            'mensaje' => ['nullable', 'string', 'max:1000'],
            'planId' => ['nullable', 'integer', Rule::exists('plans', 'id')->where('activo', true)->where('publico', true)],
        ];
    }

    protected function messages(): array
    {
        return [
            ...CrearEmpresaAction::messages(),
            'slug.unique' => 'Ese subdominio ya está tomado, elegí otro.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'nombreEmpresa' => 'nombre de la empresa',
            'slug' => 'subdominio',
            'contactoNombre' => 'nombre de contacto',
            'email' => 'correo',
            'planId' => 'plan',
        ];
    }

    public function render()
    {
        return view('livewire.producto.registro', [
            'dominioCentral' => parse_url(config('app.url'), PHP_URL_HOST),
            'planes' => Plan::ofrecidos()->get(),
        ]);
    }
}
