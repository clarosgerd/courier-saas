<?php

namespace App\Http\Controllers\Api;

use App\Actions\ActualizarEmpresaAction;
use App\Actions\CalcularUsoEmpresaAction;
use App\Actions\CrearEmpresaAction;
use App\Actions\EvaluarSaludEmpresaAction;
use App\Actions\ReactivarEmpresaAction;
use App\Actions\SuspenderEmpresaAction;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageBACK -- "empresas afiliadas" (4.6 del documento guía).
 */
class EmpresaController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Tenant::with('plan')->orderBy('created_at', 'desc')
                ->get(['id', 'name', 'slug', 'custom_domain', 'plan_id', 'status', 'created_at']),
        ]);
    }

    public function show(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => $tenant->load('plan')]);
    }

    /**
     * Alta real de una empresa + su primer admin (T39). La contraseña
     * temporal sale UNA sola vez en esta respuesta -- igual criterio que
     * `EnlaceDestinatario`/`webhook_token`: nunca se vuelve a poder leer en
     * claro después de esto, el admin la cambia en su primer login.
     */
    public function store(Request $request, CrearEmpresaAction $action): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('tenants', 'id'), Rule::unique('tenants', 'slug')],
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            'status' => ['nullable', Rule::in(['trial', 'active', 'suspended'])],
            'custom_domain' => ['nullable', 'string', 'max:150'],
            'admin_nombre' => ['required', 'string', 'max:150'],
            'admin_email' => ['required', 'email', 'max:150'],
        ], [
            'slug.regex' => 'El identificador solo puede tener minúsculas, números y guiones (ej. empresa-acme).',
        ]);

        $resultado = $action->handle($data);

        return response()->json([
            'data' => [
                'tenant' => $resultado['tenant']->only(['id', 'name', 'slug', 'status', 'plan_id']),
                'dominio' => $resultado['dominio'],
                'admin' => $resultado['admin']->only(['id', 'name', 'email']),
                'password_temporal' => $resultado['password_temporal'],
            ],
        ], 201);
    }

    /** Edita una empresa existente -- nunca `status` (ver `suspender()`/`reactivar()`) ni `slug`/`id`. */
    public function update(Request $request, Tenant $tenant, ActualizarEmpresaAction $action): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'exists:plans,id'],
            'custom_domain' => ['sometimes', 'nullable', 'string', 'max:150'],
            'branding_config' => ['sometimes', 'nullable', 'array'],
        ]);

        return response()->json(['data' => $action->handle($tenant, $data)->only(['id', 'name', 'slug', 'status', 'plan_id', 'custom_domain', 'branding_config'])]);
    }

    /** Bloquea la empresa de verdad (`RejectSuspendedTenant`), no solo guarda un estado. */
    public function suspender(Tenant $tenant, SuspenderEmpresaAction $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($tenant)->only(['id', 'status'])]);
    }

    public function reactivar(Tenant $tenant, ReactivarEmpresaAction $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($tenant)->only(['id', 'status'])]);
    }

    /**
     * "Límites" (4.6) -- solo mide y reporta, no bloquea (decisión del
     * usuario: "el cobro del SaaS se definirá después", sin un modelo de
     * cobro cerrado no corresponde bloquear la operación real de nadie).
     */
    public function uso(Tenant $tenant, CalcularUsoEmpresaAction $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($tenant)]);
    }

    /**
     * "Monitoreo" (4.6) -- errores y salud de la empresa (`uso` ya cubre
     * la parte de uso). `bd_alcanzable` abre y cierra una conexión real a
     * la BD del tenant; los fallos vienen de `failed_jobs` (central,
     * identificados por `tenant_id` en el payload).
     */
    public function salud(Tenant $tenant, EvaluarSaludEmpresaAction $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($tenant)]);
    }
}
