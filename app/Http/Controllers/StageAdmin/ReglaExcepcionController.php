<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Excepcion;
use App\Models\ReglaExcepcion;
use App\Models\Servicio;
use App\Models\User;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-16 Reglas de excepción y SLA (F2 en la spec) -- por ahora solo la
 * CONFIGURACIÓN: qué se considera excepción, severidad y a qué rol avisar. Todavía no hay un
 * proceso que las evalúe solo; las excepciones (`excepcion`) hoy se registran desde la operación.
 *
 * SLA por servicio: las horas comprometidas están en el servicio (`horas_compromiso`, ADM-07);
 * el umbral de riesgo ("alertar al 80 % del plazo") es `parametros.umbral_pct` de una regla
 * RIESGO_SLA. `GET /sla` junta las dos cosas para la pestaña de la app.
 */
#[Group('ADM-16 Reglas de excepción y SLA', weight: 16)]
class ReglaExcepcionController extends Controller
{
    public const TIPOS = [
        'SIN_LECTURA' => 'Pieza sin lectura en N horas (ej. en almacén).',
        'FUERA_SECUENCIA' => 'Lectura fuera de la secuencia esperada de estados.',
        'FALTANTE_MANIFIESTO' => 'Pieza del manifiesto que no llegó.',
        'SOBRANTE' => 'Pieza que llegó sin estar en el manifiesto.',
        'RIESGO_SLA' => 'Envío cerca de vencer el plazo comprometido del servicio.',
        'DANO' => 'Pieza reportada con daño.',
        'CAMBIO_NO_APLICADO' => 'Cambio pedido por el destinatario que no se aplicó.',
        'SIN_SINCRONIZAR' => 'Dispositivo de mensajero sin sincronizar en N horas.',
    ];

    public function index(): JsonResponse
    {
        $reglas = ReglaExcepcion::withCount(['excepciones as abiertas_count' => fn ($q) => $q->where('estado', '<>', 'CERRADA')])
            ->orderByDesc('activa')->orderBy('codigo')->get();

        return response()->json([
            'data' => $reglas->map(fn (ReglaExcepcion $r) => $this->json($r)),
            'tipos' => collect(self::TIPOS)->map(fn ($d, $tipo) => ['codigo' => $tipo, 'descripcion' => $d])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizarCodigo($request);
        $datos = $request->validate($this->reglas());
        $regla = ReglaExcepcion::create($datos + ['parametros' => []]);

        return response()->json(['data' => $this->json($regla->loadCount(['excepciones as abiertas_count' => fn ($q) => $q->where('estado', '<>', 'CERRADA')]))], 201);
    }

    #[BodyParameter('codigo', type: 'string')]
    #[BodyParameter('tipo', type: 'string', description: 'Uno de GET /admin/reglas-excepcion → tipos.')]
    #[BodyParameter('descripcion', type: 'string')]
    #[BodyParameter('severidad', type: '\'BAJA\'|\'MEDIA\'|\'ALTA\'')]
    #[BodyParameter('rol_notificar', type: 'string|null')]
    #[BodyParameter('activa', type: 'bool')]
    #[BodyParameter('parametros', type: 'array{horas?: int, estados?: list<string>, umbral_pct?: int}')]
    public function update(Request $request, ReglaExcepcion $regla): JsonResponse
    {
        $this->normalizarCodigo($request);
        $reglas = collect($this->reglas($regla->id))->map(fn ($r, $campo) => str_starts_with($campo, 'parametros.') ? $r : ['sometimes', ...$r])->all();
        $regla->update($request->validate($reglas));

        return response()->json(['data' => $this->json($regla->fresh()->loadCount(['excepciones as abiertas_count' => fn ($q) => $q->where('estado', '<>', 'CERRADA')]))]);
    }

    /** Pestaña "SLA por servicio": horas comprometidas de cada servicio + umbral de las reglas RIESGO_SLA activas. */
    public function sla(): JsonResponse
    {
        $umbral = ReglaExcepcion::where('tipo', 'RIESGO_SLA')->where('activa', true)->get()
            ->map(fn ($r) => $r->parametros['umbral_pct'] ?? null)->filter()->min();

        return response()->json(['data' => [
            'umbral_riesgo_pct' => $umbral,
            'servicios' => Servicio::orderBy('nombre')->get(['id', 'codigo', 'nombre', 'horas_compromiso', 'activo'])->map(fn ($s) => [
                ...$s->only(['id', 'codigo', 'nombre', 'horas_compromiso', 'activo']),
                'alertar_a_las_horas' => $umbral && $s->horas_compromiso ? round($s->horas_compromiso * $umbral / 100, 1) : null,
            ]),
            'excepciones_abiertas' => Excepcion::where('estado', '<>', 'CERRADA')->count(),
        ]]);
    }

    private function reglas(?int $ignorarId = null): array
    {
        return [
            'codigo' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('regla_excepcion', 'codigo')->ignore($ignorarId)],
            'tipo' => ['required', Rule::in(array_keys(self::TIPOS))],
            'descripcion' => ['required', 'string', 'max:200'],
            'severidad' => ['required', Rule::in(['BAJA', 'MEDIA', 'ALTA'])],
            'rol_notificar' => ['nullable', Rule::in(array_keys(User::ROLES))],
            'activa' => ['boolean'],
            'parametros' => ['sometimes', 'array:horas,estados,umbral_pct'],
            'parametros.horas' => ['sometimes', 'integer', 'min:1', 'max:720'],
            'parametros.estados' => ['sometimes', 'array'],
            'parametros.estados.*' => ['string', 'max:10'],
            'parametros.umbral_pct' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    private function normalizarCodigo(Request $request): void
    {
        if ($request->has('codigo')) {
            $request->merge(['codigo' => Str::upper(trim((string) $request->input('codigo')))]);
        }
    }

    private function json(ReglaExcepcion $r): array
    {
        return [
            'id' => $r->id,
            'codigo' => $r->codigo,
            'tipo' => $r->tipo,
            'descripcion' => $r->descripcion,
            'parametros' => (object) ($r->parametros ?? []),
            'severidad' => $r->severidad,
            'rol_notificar' => $r->rol_notificar,
            'activa' => (bool) $r->activa,
            'excepciones_abiertas' => (int) ($r->abiertas_count ?? 0),
        ];
    }
}
