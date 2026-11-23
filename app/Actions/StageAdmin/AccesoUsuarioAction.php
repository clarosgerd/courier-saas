<?php

namespace App\Actions\StageAdmin;

use App\Mail\AccesoUsuarioEmpresa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-04 -- todo lo que cambia el acceso de un usuario de la empresa. Corre con la
 * tenancy ya inicializada (request a {slug}.courier-saas.test/api/admin/...).
 *
 * Contraseñas temporales: mismo criterio que el alta de empresa -- se mandan por correo y se
 * devuelven UNA vez en la respuesta (por si el correo no llega); nunca se guardan en claro.
 * Siempre queda `debe_cambiar_password`.
 */
class AccesoUsuarioAction
{
    /** @return array{usuario: User, password_temporal: string, correo_enviado: bool} */
    public function invitar(array $datos): array
    {
        $password = Str::password(14, symbols: false);

        $usuario = DB::transaction(function () use ($datos, $password) {
            $usuario = User::create([
                'name' => $datos['name'],
                'email' => Str::lower($datos['email']),
                'phone' => $datos['phone'] ?? null,
                'role' => $datos['role'],
                'password' => $password,
                'debe_cambiar_password' => true,
                'is_active' => true,
            ]);
            $usuario->sucursales()->sync($datos['sucursal_ids'] ?? []);

            return $usuario;
        });

        return ['usuario' => $usuario, 'password_temporal' => $password, 'correo_enviado' => $this->enviar($usuario, $password, 'invitacion')];
    }

    /** @return array{usuario: User, password_temporal: string, correo_enviado: bool} */
    public function restablecer(User $usuario): array
    {
        $password = Str::password(14, symbols: false);
        $usuario->update(['password' => $password, 'debe_cambiar_password' => true]);
        $usuario->tokens()->delete();
        activity()->performedOn($usuario)->causedBy(auth('sanctum')->user())->event('acceso_restablecido')->log("Acceso restablecido para {$usuario->email}");

        return ['usuario' => $usuario, 'password_temporal' => $password, 'correo_enviado' => $this->enviar($usuario, $password, 'restablecido')];
    }

    public function bloquear(User $usuario, User $actor): User
    {
        if ($usuario->is($actor)) {
            throw ValidationException::withMessages(['usuario' => 'No podés bloquear tu propio usuario.']);
        }
        $this->exigirOtroAdminActivo($usuario);

        $usuario->update(['is_active' => false]);
        $usuario->tokens()->delete(); // corta las sesiones de la app en el acto

        return $usuario;
    }

    public function desbloquear(User $usuario): User
    {
        $usuario->update(['is_active' => true]);

        return $usuario;
    }

    /** La empresa nunca puede quedarse sin un admin activo (nadie podría administrarla salvo StageBACK). */
    public function exigirOtroAdminActivo(User $usuario): void
    {
        if ($usuario->role === 'admin' && $usuario->is_active
            && ! User::where('role', 'admin')->where('is_active', true)->whereKeyNot($usuario->id)->exists()) {
            throw ValidationException::withMessages(['usuario' => 'Es el único administrador activo de la empresa: creá o activá otro antes.']);
        }
    }

    private function enviar(User $usuario, string $password, string $motivo): bool
    {
        try {
            Mail::to($usuario->email)->send(new AccesoUsuarioEmpresa(tenant(), $usuario, $password, $motivo));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
