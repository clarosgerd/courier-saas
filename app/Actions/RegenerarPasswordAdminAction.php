<?php

namespace App\Actions;

use App\Mail\AccesoRestablecido;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * StageBACK, ficha de empresa: nueva contraseña TEMPORAL para un admin de la empresa (correo de
 * aprobación que no llegó, contraseña olvidada). Igual que en el alta: obliga a cambiarla en el
 * próximo ingreso, se envía por correo y se devuelve para mostrarla una sola vez -- nunca se
 * guarda en claro. Queda en el historial de la empresa (quién, a qué usuario), sin la contraseña.
 */
class RegenerarPasswordAdminAction
{
    /** @return array{email: string, password_temporal: string, correo_enviado: bool} */
    public function handle(Tenant $tenant, int $userId, SuperAdmin $revisor): array
    {
        $passwordTemporal = Str::password(16);

        // Nada de throw DENTRO de run(): stancl no termina la tenancy si el callback explota, y la
        // conexión por defecto queda apuntando a la BD de la empresa para el resto del request.
        $email = $tenant->run(function () use ($userId, $passwordTemporal) {
            $admin = User::where('role', 'admin')->find($userId);
            $admin?->update(['password' => $passwordTemporal, 'debe_cambiar_password' => true]);

            return $admin?->email;
        });

        if ($email === null) {
            throw ValidationException::withMessages(['admin' => 'Ese usuario no es administrador de esta empresa.']);
        }

        activity()->performedOn($tenant)->causedBy($revisor)->event('password_regenerada')
            ->log("Contraseña temporal regenerada para {$email}");

        try {
            Mail::to($email)->send(new AccesoRestablecido($tenant, $email, $passwordTemporal));
            $correoEnviado = true;
        } catch (\Throwable $e) {
            report($e);
            $correoEnviado = false;
        }

        return ['email' => $email, 'password_temporal' => $passwordTemporal, 'correo_enviado' => $correoEnviado];
    }
}
