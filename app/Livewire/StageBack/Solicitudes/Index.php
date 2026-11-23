<?php

namespace App\Livewire\StageBack\Solicitudes;

use App\Actions\AprobarSolicitudEmpresaAction;
use App\Mail\SolicitudRechazada;
use App\Models\SolicitudEmpresa;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Solicitudes del registro público (courier-saas.test/registro). Aprobar llama a
 * `AprobarSolicitudEmpresaAction` (que a su vez usa `CrearEmpresaAction`, el mismo alta que el
 * wizard) y muestra UNA vez la contraseña temporal del admin -- mismo criterio que el wizard:
 * nunca se guarda en ningún lado.
 */
#[Layout('components.layouts.stageback')]
class Index extends Component
{
    public string $estado = 'pendiente';

    public ?int $rechazandoId = null;

    public string $motivoRechazo = '';

    public ?string $error = null;

    /** @var ?array{empresa: string, dominio: string, email: string, password_temporal: string, tenant_id: string, correo_enviado: bool} */
    public ?array $aprobada = null;

    public function aprobar(int $id): void
    {
        $this->error = null;
        $this->aprobada = null;
        $solicitud = SolicitudEmpresa::findOrFail($id);

        try {
            $resultado = (new AprobarSolicitudEmpresaAction)->handle($solicitud, auth('super_admin_web')->user());
        } catch (ValidationException $e) {
            $this->error = collect($e->errors())->flatten()->first();

            return;
        } catch (\Throwable $e) {
            $this->error = 'No se pudo crear la empresa: '.$e->getMessage();

            return;
        }

        $this->aprobada = [
            'empresa' => $resultado['tenant']->name,
            'dominio' => $resultado['dominio'],
            'email' => $resultado['admin']->email,
            'password_temporal' => $resultado['password_temporal'],
            'tenant_id' => $resultado['tenant']->id,
            'correo_enviado' => $resultado['correo_enviado'],
        ];
    }

    public function iniciarRechazo(int $id): void
    {
        $this->rechazandoId = $id;
        $this->motivoRechazo = '';
    }

    public function cancelarRechazo(): void
    {
        $this->rechazandoId = null;
    }

    public function rechazar(): void
    {
        $this->validate(['motivoRechazo' => ['required', 'string', 'max:500']], [], ['motivoRechazo' => 'motivo']);

        $solicitud = SolicitudEmpresa::pendientes()->findOrFail($this->rechazandoId);
        $solicitud->update([
            'estado' => 'rechazada',
            'motivo_rechazo' => $this->motivoRechazo,
            'revisado_por' => auth('super_admin_web')->id(),
            'revisado_at' => now(),
        ]);

        try {
            Mail::to($solicitud->email)->send(new SolicitudRechazada($solicitud));
        } catch (\Throwable $e) {
            report($e);
            $this->error = "Solicitud rechazada, pero no se pudo enviar el correo a {$solicitud->email}.";
        }

        $this->rechazandoId = null;
    }

    public function render()
    {
        return view('livewire.stage-back.solicitudes.index', [
            'solicitudes' => SolicitudEmpresa::with('revisor')
                ->when($this->estado, fn ($q) => $q->where('estado', $this->estado))
                ->latest()
                ->get(),
            'dominioCentral' => parse_url(config('app.url'), PHP_URL_HOST),
        ]);
    }
}
