<?php

namespace App\Actions;

use App\Mail\EmpresaAprobada;
use App\Models\SolicitudEmpresa;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Aprobar = el alta real, vía `CrearEmpresaAction` tal cual (mismo camino que el wizard de
 * StageBACK): crea la BD del tenant, el subdominio {slug}.courier-saas.test y el admin con
 * contraseña temporal. La empresa nace en `trial` con el plan que eligió quien se registró, o el
 * que el super admin indique al aprobar (puede ser ninguno).
 */
class AprobarSolicitudEmpresaAction
{
    /**
     * @return array{tenant: Tenant, dominio: string, admin: User, password_temporal: string, correo_enviado: bool}
     *
     * @throws ValidationException si el slug ya no está libre (otra empresa lo tomó mientras la solicitud esperaba)
     */
    public function handle(SolicitudEmpresa $solicitud, SuperAdmin $revisor, ?int $planId = null): array
    {
        if ($solicitud->estado !== 'pendiente') {
            throw ValidationException::withMessages(['solicitud' => 'Esta solicitud ya fue revisada.']);
        }

        $planId ??= $solicitud->plan_id;

        $datos = [
            'plan_id' => $planId,
            'name' => $solicitud->nombre_empresa,
            'slug' => $solicitud->slug,
            'status' => 'trial',
            'admin_nombre' => $solicitud->contacto_nombre,
            'admin_email' => $solicitud->email,
        ];
        Validator::make($datos, CrearEmpresaAction::rules(), CrearEmpresaAction::messages())->validate();

        $resultado = (new CrearEmpresaAction)->handle($datos);

        $solicitud->update([
            'estado' => 'aprobada',
            'plan_id' => $planId,
            'tenant_id' => $resultado['tenant']->id,
            'revisado_por' => $revisor->id,
            'revisado_at' => now(),
        ]);

        // La empresa ya existe: si el correo falla no se deshace nada -- StageBACK avisa y muestra
        // la contraseña temporal para mandarla a mano.
        try {
            Mail::to($solicitud->email)->send(new EmpresaAprobada($solicitud, $resultado['dominio'], $resultado['password_temporal']));
            $resultado['correo_enviado'] = true;
        } catch (\Throwable $e) {
            report($e);
            $resultado['correo_enviado'] = false;
        }

        return $resultado;
    }
}
