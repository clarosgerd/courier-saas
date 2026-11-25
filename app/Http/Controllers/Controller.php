<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * ADM-04 · roles por sucursal: corta con 403 si el usuario no tiene `$permiso` en esa sucursal
     * (un rol adicional limitado a otra sucursal no alcanza). Sin sucursal, no restringe.
     */
    protected function exigirPermisoEnSucursal(Request $request, string $permiso, ?int $sucursalId): void
    {
        if ($sucursalId !== null && ! $request->user()->tienePermisoEn($sucursalId, $permiso)) {
            abort(response()->json([
                'message' => 'No tenés permiso para esta acción en esa sucursal.',
                'codigo' => 'SIN_PERMISO', 'permiso' => $permiso, 'sucursal_id' => $sucursalId,
            ], 403));
        }
    }

    /**
     * Para un registro con sucursal (o sin ella, que es "de toda la empresa"): con sucursal, el
     * permiso tiene que valer ahí; sin sucursal, tiene que tenerlo en todas (un rol limitado a una
     * sucursal no alcanza).
     */
    protected function exigirPermisoSobreRegistro(Request $request, string $permiso, ?int $sucursalId): void
    {
        if ($sucursalId !== null) {
            $this->exigirPermisoEnSucursal($request, $permiso, $sucursalId);
        } elseif ($this->sucursalesPermitidas($request, $permiso) !== null) {
            abort(response()->json([
                'message' => 'Es de toda la empresa: tu permiso vale solo en algunas sucursales.',
                'codigo' => 'SIN_PERMISO', 'permiso' => $permiso, 'sucursal_id' => null,
            ], 403));
        }
    }

    /** @return list<int>|null sucursales donde tiene el permiso (null = todas) */
    protected function sucursalesPermitidas(Request $request, string $permiso): ?array
    {
        return $request->user()->sucursalesConPermiso($permiso);
    }
}
