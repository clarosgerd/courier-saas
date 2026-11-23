<?php

namespace App\Actions;

use App\Models\SolicitudEmpresa;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Aprobar = el alta real, vía `CrearEmpresaAction` tal cual (mismo camino que el wizard de
 * StageBACK): crea la BD del tenant, el subdominio {slug}.courier-saas.test y el admin con
 * contraseña temporal. La empresa nace en `trial`, sin plan -- el super admin lo asigna después
 * desde la ficha, igual que con cualquier otra empresa.
 */
class AprobarSolicitudEmpresaAction
{
    /**
     * @return array{tenant: Tenant, dominio: string, admin: User, password_temporal: string}
     *
     * @throws ValidationException si el slug ya no está libre (otra empresa lo tomó mientras la solicitud esperaba)
     */
    public function handle(SolicitudEmpresa $solicitud, SuperAdmin $revisor): array
    {
        if ($solicitud->estado !== 'pendiente') {
            throw ValidationException::withMessages(['solicitud' => 'Esta solicitud ya fue revisada.']);
        }

        $datos = [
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
            'tenant_id' => $resultado['tenant']->id,
            'revisado_por' => $revisor->id,
            'revisado_at' => now(),
        ]);

        return $resultado;
    }
}
