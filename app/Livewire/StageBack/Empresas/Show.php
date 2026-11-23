<?php

namespace App\Livewire\StageBack\Empresas;

use App\Actions\ActualizarEmpresaAction;
use App\Actions\CalcularUsoEmpresaAction;
use App\Actions\ReactivarEmpresaAction;
use App\Actions\RegenerarPasswordAdminAction;
use App\Actions\SuspenderEmpresaAction;
use App\Mail\PlanCambiado;
use App\Models\Plan;
use App\Models\SolicitudEmpresa;
use App\Models\Tenant;
use App\Models\User;
use App\Support\UrlEmpresa;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Activitylog\Models\Activity;

/**
 * BCK-02 (ficha). Reusa las mismas Actions que `EmpresaController` --
 * nunca se llama al controller por HTTP, se llama directo al Action, igual
 * que hace el controller.
 */
#[Layout('components.layouts.stageback')]
class Show extends Component
{
    public Tenant $tenant;

    public bool $editando = false;

    public string $name = '';

    public ?int $planId = null;

    public string $customDomain = '';

    public ?string $error = null;

    public ?string $avisoPlan = null;

    /** @var ?array{email: string, password_temporal: string, correo_enviado: bool} */
    public ?array $passwordRegenerada = null;

    public function regenerarPassword(int $userId): void
    {
        $this->error = null;
        $this->passwordRegenerada = null;

        try {
            $this->passwordRegenerada = (new RegenerarPasswordAdminAction)->handle($this->tenant, $userId, auth('super_admin_web')->user());
        } catch (ValidationException $e) {
            $this->error = collect($e->errors())->flatten()->first();
        }
    }

    public function mount(Tenant $tenant): void
    {
        $this->tenant = $tenant->load('plan');
    }

    public function editar(): void
    {
        $this->name = $this->tenant->name ?? '';
        $this->planId = $this->tenant->plan_id;
        $this->customDomain = $this->tenant->custom_domain ?? '';
        $this->editando = true;
    }

    public function guardar(): void
    {
        $data = $this->validate([
            'name' => ActualizarEmpresaAction::rules()['name'],
            'planId' => ActualizarEmpresaAction::rules()['plan_id'],
            'customDomain' => ActualizarEmpresaAction::rules()['custom_domain'],
        ], [], ['planId' => 'plan', 'customDomain' => 'dominio propio']);

        $planAnterior = $this->tenant->plan;
        $this->avisoPlan = null;

        $this->tenant = (new ActualizarEmpresaAction)->handle($this->tenant, [
            'name' => $data['name'],
            'plan_id' => $data['planId'],
            'custom_domain' => $data['customDomain'] ?: null,
        ])->load('plan');

        if ($planAnterior?->id !== $this->tenant->plan_id) {
            $this->avisarCambioDePlan($planAnterior);
        }

        $this->editando = false;
    }

    /** Avisa a los admins activos de la empresa. Si el correo falla, el cambio ya quedó hecho igual. */
    private function avisarCambioDePlan(?Plan $planAnterior): void
    {
        $destinatarios = $this->administradores()?->where('is_active', true)->pluck('email') ?? collect();
        if ($destinatarios->isEmpty()) {
            $this->avisoPlan = 'Plan actualizado. La empresa no tiene administradores activos a quienes avisar.';

            return;
        }

        try {
            Mail::to($destinatarios->all())->send(new PlanCambiado($this->tenant, $planAnterior, $this->tenant->plan));
            $this->avisoPlan = 'Plan actualizado. Se avisó por correo a '.$destinatarios->implode(', ').'.';
        } catch (\Throwable $e) {
            report($e);
            $this->avisoPlan = 'Plan actualizado, pero no se pudo enviar el aviso por correo.';
        }
    }

    public function suspender(): void
    {
        $this->accionDeEstado(fn () => (new SuspenderEmpresaAction)->handle($this->tenant));
    }

    public function reactivar(): void
    {
        $this->accionDeEstado(fn () => (new ReactivarEmpresaAction)->handle($this->tenant));
    }

    /**
     * Los admins viven en la BD de la empresa, no en central -- se abre su conexión solo para esto.
     * `null` si esa BD no responde: la ficha se tiene que poder abrir igual (es justo donde se
     * diagnostica una empresa con problemas).
     *
     * @return ?Collection<int, User>
     */
    private function administradores(): ?Collection
    {
        try {
            return $this->tenant->run(fn () => User::where('role', 'admin')->orderBy('id')
                ->get(['id', 'name', 'email', 'is_active', 'debe_cambiar_password', 'created_at']));
        } catch (\Throwable $e) {
            // Tenant::run() de stancl no tiene `finally`: si el callback explota, la tenancy queda
            // inicializada y el resto de la ficha consultaría central contra la BD de la empresa.
            tenancy()->end();
            report($e);

            return null;
        }
    }

    /**
     * Uso del mes contra el plan (solo medición: el cobro del SaaS queda fuera de esta versión).
     * `null` si la BD de la empresa no responde, mismo criterio que `administradores()`.
     */
    private function uso(): ?array
    {
        try {
            return (new CalcularUsoEmpresaAction)->handle($this->tenant);
        } catch (\Throwable $e) {
            tenancy()->end();
            report($e);

            return null;
        }
    }

    private function accionDeEstado(\Closure $accion): void
    {
        $this->error = null;

        try {
            $this->tenant = $accion()->load('plan');
        } catch (ValidationException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function render()
    {
        $dominio = $this->tenant->dominioPrincipal();

        return view('livewire.stage-back.empresas.show', [
            'dominio' => $dominio,
            'sitioUrl' => UrlEmpresa::para($dominio),
            'panelUrl' => UrlEmpresa::para($dominio, '/login'),
            'administradores' => $this->administradores(),
            'uso' => $this->uso(),
            'solicitud' => SolicitudEmpresa::with('revisor')->where('tenant_id', $this->tenant->id)->latest()->first(),
            'planes' => Plan::orderBy('name')->get(),
            // orderByDesc('id') como desempate de created_at -- dos cambios seguidos pueden
            // compartir el mismo segundo, y 'id' es el único orden que no depende del reloj.
            'historial' => Activity::forSubject($this->tenant)->orderByDesc('created_at')->orderByDesc('id')->get(),
        ]);
    }
}
