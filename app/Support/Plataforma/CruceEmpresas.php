<?php

namespace App\Support\Plataforma;

use App\Models\Tenant;
use Illuminate\Support\Facades\Auth;

/**
 * Trabajar un momento en la base de OTRA empresa de la plataforma (convenios entre empresas:
 * interlínea con aerolíneas, envíos encadenados al interior).
 *
 * Vuelve siempre a la empresa original, también si falla. Mientras tanto no hay usuario autenticado
 * (el de una empresa no existe en la otra). Llamarlo SIEMPRE fuera de transacciones: cambiar de
 * empresa cambia la conexión de base de datos.
 */
class CruceEmpresas
{
    public static function en(Tenant $t, callable $fn): mixed
    {
        $original = tenant();
        $usuario = Auth::user();
        tenancy()->initialize($t);
        try {
            Auth::forgetUser();

            return $fn();
        } finally {
            $original ? tenancy()->initialize($original) : tenancy()->end();
            $usuario ? Auth::setUser($usuario) : Auth::forgetUser();
        }
    }

    /** La otra empresa por su subdominio o su id. */
    public static function empresa(string $slugOId): ?Tenant
    {
        return Tenant::where('slug', $slugOId)->orWhere('id', $slugOId)->first();
    }
}
