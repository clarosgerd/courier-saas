<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Excepcion;
use App\Models\ReglaExcepcion;
use App\Models\Servicio;
use App\Support\Excepciones\MotorExcepciones;
use App\Support\Permisos\CatalogoPermisos;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-16 Reglas de excepción y SLA (F2 en la spec): qué se considera excepción,
 * severidad, responsable por defecto y a qué rol avisar. Las evalúa `MotorExcepciones` cada 15
 * minutos (y al cerrar una recepción física); lo detectado va a la bandeja `/api/excepciones`.
 * `POST /evaluar` corre el motor en el acto; `POST /predeterminadas` carga un juego inicial.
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

    /** Juego inicial de `POST /predeterminadas` (se crean las que falten, por código). */
    private const PREDETERMINADAS = [
        'SIN-LECT-24' => ['tipo' => 'SIN_LECTURA', 'descripcion' => 'Pieza en almacén o tránsito sin lectura en 24 h', 'severidad' => 'MEDIA', 'rol_notificar' => 'despachador', 'parametros' => ['horas' => 24, 'estados' => ['ALO', 'ALD', 'HUB', 'ARR']]],
        'SIN-LECT-48' => ['tipo' => 'SIN_LECTURA', 'descripcion' => 'Pieza sin lectura en 48 h (posible pérdida)', 'severidad' => 'ALTA', 'rol_notificar' => 'admin', 'parametros' => ['horas' => 48, 'estados' => ['ALO', 'ALD', 'HUB', 'ARR', 'CUS']]],
        'SECUENCIA' => ['tipo' => 'FUERA_SECUENCIA', 'descripcion' => 'Lectura después de entregada o retroceso a admisión', 'severidad' => 'MEDIA', 'parametros' => ['horas' => 24]],
        'FALTANTE' => ['tipo' => 'FALTANTE_MANIFIESTO', 'descripcion' => 'Pieza faltante al cerrar la recepción física', 'severidad' => 'ALTA', 'rol_notificar' => 'despachador', 'parametros' => []],
        'SOBRANTE' => ['tipo' => 'SOBRANTE', 'descripcion' => 'Pieza sobrante en la recepción', 'severidad' => 'MEDIA', 'parametros' => []],
        'DANO' => ['tipo' => 'DANO', 'descripcion' => 'Pieza recibida con daño', 'severidad' => 'ALTA', 'rol_notificar' => 'admin', 'parametros' => []],
        'SLA-80' => ['tipo' => 'RIESGO_SLA', 'descripcion' => 'Envío al 80 % del plazo del servicio', 'severidad' => 'MEDIA', 'rol_notificar' => 'despachador', 'parametros' => ['umbral_pct' => 80]],
        'SIN-SYNC-2H' => ['tipo' => 'SIN_SINCRONIZAR', 'descripcion' => 'Celular de mensajero sin sincronizar en 2 h de jornada', 'severidad' => 'MEDIA', 'rol_notificar' => 'despachador', 'parametros' => ['horas' => 2]],
        'CAMBIO-4H' => ['tipo' => 'CAMBIO_NO_APLICADO', 'descripcion' => 'Cambio del destinatario sin resolver en 4 h', 'severidad' => 'MEDIA', 'rol_notificar' => 'operador', 'parametros' => ['horas' => 4]],
    ];

    public function index(): JsonResponse
    {
        $reglas = ReglaExcepcion::with('responsable:id,name')
            ->withCount(['excepciones as abiertas_count' => fn ($q) => $q->where('estado', '<>', 'CERRADA')])
            ->orderByDesc('activa')->orderBy('codigo')->get();

        return response()->json([
            'data' => $reglas->map(fn (ReglaExcepcion $r) => $this->json($r)),
            'tipos' => collect(self::TIPOS)->map(fn ($d, $tipo) => [
                'codigo' => $tipo, 'descripcion' => $d,
                'evaluable' => isset(MotorExcepciones::EVALUABLES[$tipo]),
                'parametros' => (object) (MotorExcepciones::EVALUABLES[$tipo] ?? []),
            ])->values(),
        ]);
    }

    #[BodyParameter('codigo', type: 'string', required: true)]
    #[BodyParameter('tipo', type: 'string', description: 'Uno de GET /admin/reglas-excepcion → tipos.', required: true)]
    #[BodyParameter('descripcion', type: 'string', required: true)]
    #[BodyParameter('severidad', type: '\'BAJA\'|\'MEDIA\'|\'ALTA\'', required: true)]
    #[BodyParameter('rol_notificar', type: 'string|null', description: 'Rol al que se avisa por correo lo nuevo que detecta.')]
    #[BodyParameter('responsable_id', type: 'int|null', description: 'Responsable por defecto: lo detectado nace asignado (EN_GESTION).')]
    #[BodyParameter('activa', type: 'bool')]
    #[BodyParameter('parametros', type: 'array{horas?: int, estados?: list<string>, umbral_pct?: int}', description: 'Según el tipo (ver tipos[].parametros): SIN_LECTURA horas+estados, RIESGO_SLA umbral_pct, FUERA_SECUENCIA y CAMBIO_NO_APLICADO horas. Lo que falte toma el valor por defecto.')]
    public function store(Request $request): JsonResponse
    {
        $this->normalizarCodigo($request);
        $datos = $request->validate($this->reglas());
        $this->exigirParametrosDelTipo($datos['tipo'], $datos['parametros'] ?? []);
        $regla = ReglaExcepcion::create($datos + ['parametros' => []]);

        return response()->json(['data' => $this->json($this->conConteo($regla))], 201);
    }

    #[BodyParameter('codigo', type: 'string')]
    #[BodyParameter('tipo', type: 'string', description: 'Uno de GET /admin/reglas-excepcion → tipos.')]
    #[BodyParameter('descripcion', type: 'string')]
    #[BodyParameter('severidad', type: '\'BAJA\'|\'MEDIA\'|\'ALTA\'')]
    #[BodyParameter('rol_notificar', type: 'string|null')]
    #[BodyParameter('responsable_id', type: 'int|null')]
    #[BodyParameter('activa', type: 'bool')]
    #[BodyParameter('parametros', type: 'array{horas?: int, estados?: list<string>, umbral_pct?: int}')]
    public function update(Request $request, ReglaExcepcion $regla): JsonResponse
    {
        $this->normalizarCodigo($request);
        $reglas = collect($this->reglas($regla->id))->map(fn ($r, $campo) => str_starts_with($campo, 'parametros.') ? $r : ['sometimes', ...$r])->all();
        $datos = $request->validate($reglas);
        if (isset($datos['tipo']) || isset($datos['parametros'])) {
            $this->exigirParametrosDelTipo($datos['tipo'] ?? $regla->tipo, $datos['parametros'] ?? $regla->parametros ?? []);
        }
        $regla->update($datos);

        return response()->json(['data' => $this->json($this->conConteo($regla->fresh()))]);
    }

    /** Corre el motor ahora (todas las reglas activas) y devuelve qué abrió, escaló y cerró. */
    public function evaluar(MotorExcepciones $motor): JsonResponse
    {
        return response()->json(['data' => $motor->evaluar()]);
    }

    /**
     * Carga el juego inicial de reglas (las que falten, por código): sin lectura 24 h y 48 h,
     * fuera de secuencia, faltante, sobrante, daño, riesgo de SLA al 80 % y cambio sin resolver en 4 h.
     */
    public function predeterminadas(): JsonResponse
    {
        $creadas = 0;
        foreach (self::PREDETERMINADAS as $codigo => $r) {
            $creadas += (int) ReglaExcepcion::firstOrCreate(['codigo' => $codigo], $r)->wasRecentlyCreated;
        }

        return response()->json(['data' => ['creadas' => $creadas]], $creadas ? 201 : 200);
    }

    /** Pestaña "SLA por servicio": horas comprometidas de cada servicio + umbral de las reglas RIESGO_SLA activas. */
    public function sla(): JsonResponse
    {
        $umbral = ReglaExcepcion::where('tipo', 'RIESGO_SLA')->where('activa', true)->get()
            ->map(fn ($r) => $r->parametros['umbral_pct'] ?? MotorExcepciones::EVALUABLES['RIESGO_SLA']['umbral_pct'])->filter()->min();

        return response()->json(['data' => [
            'umbral_riesgo_pct' => $umbral,
            'servicios' => Servicio::orderBy('nombre')->get(['id', 'codigo', 'nombre', 'horas_compromiso', 'activo'])->map(fn ($s) => [
                ...$s->only(['id', 'codigo', 'nombre', 'horas_compromiso', 'activo']),
                'alertar_a_las_horas' => $umbral && $s->horas_compromiso ? round($s->horas_compromiso * $umbral / 100, 1) : null,
            ]),
            'excepciones_abiertas' => Excepcion::where('estado', '<>', 'CERRADA')->count(),
        ]]);
    }

    /** "Sin lectura en 24 h en ALO, ALD" -- la columna "condición" de la tabla. */
    public static function condicionTexto(ReglaExcepcion $r): string
    {
        $p = [...(MotorExcepciones::EVALUABLES[$r->tipo] ?? []), ...($r->parametros ?? [])];

        return match ($r->tipo) {
            'SIN_LECTURA' => "Sin lectura en {$p['horas']} h en ".implode(', ', $p['estados']),
            'FUERA_SECUENCIA' => "Lectura después de entregada o retroceso a admisión (últimas {$p['horas']} h)",
            'FALTANTE_MANIFIESTO' => 'Pieza faltante al cerrar la recepción física',
            'SOBRANTE' => 'Pieza sobrante en la recepción',
            'DANO' => 'Pieza recibida con daño',
            'RIESGO_SLA' => "Al {$p['umbral_pct']} % del plazo comprometido del servicio",
            'CAMBIO_NO_APLICADO' => "Cambio del destinatario sin resolver en {$p['horas']} h",
            'SIN_SINCRONIZAR' => "Celular de mensajero sin sincronizar en {$p['horas']} h con la jornada abierta",
            default => $r->tipo,
        };
    }

    private function reglas(?int $ignorarId = null): array
    {
        return [
            'codigo' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('regla_excepcion', 'codigo')->ignore($ignorarId)],
            'tipo' => ['required', Rule::in(array_keys(self::TIPOS))],
            'descripcion' => ['required', 'string', 'max:200'],
            'severidad' => ['required', Rule::in(['BAJA', 'MEDIA', 'ALTA'])],
            'rol_notificar' => ['nullable', 'string', Rule::exists('rol', 'codigo')->whereNotIn('codigo', CatalogoPermisos::ROLES_PORTAL)],
            'responsable_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'activa' => ['boolean'],
            'parametros' => ['sometimes', 'array:horas,estados,umbral_pct'],
            'parametros.horas' => ['sometimes', 'integer', 'min:1', 'max:720'],
            'parametros.estados' => ['sometimes', 'array'],
            'parametros.estados.*' => ['string', Rule::exists('estado_tracking', 'codigo')],
            'parametros.umbral_pct' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** Cada tipo usa solo sus parámetros (ver MotorExcepciones::EVALUABLES). */
    private function exigirParametrosDelTipo(string $tipo, array $parametros): void
    {
        $permitidos = array_keys(MotorExcepciones::EVALUABLES[$tipo] ?? []);
        $sobran = array_diff(array_keys($parametros), $permitidos);
        if ($sobran) {
            throw ValidationException::withMessages(['parametros' => "El tipo {$tipo} no usa: ".implode(', ', $sobran).'.'
                .($permitidos ? ' Usa: '.implode(', ', $permitidos).'.' : ' No lleva parámetros.')]);
        }
        if (array_key_exists('estados', $parametros) && ! $parametros['estados']) {
            throw ValidationException::withMessages(['parametros.estados' => 'Indicá al menos un estado.']);
        }
    }

    private function normalizarCodigo(Request $request): void
    {
        if ($request->has('codigo')) {
            $request->merge(['codigo' => Str::upper(trim((string) $request->input('codigo')))]);
        }
    }

    private function conConteo(ReglaExcepcion $regla): ReglaExcepcion
    {
        return $regla->load('responsable:id,name')->loadCount(['excepciones as abiertas_count' => fn ($q) => $q->where('estado', '<>', 'CERRADA')]);
    }

    private function json(ReglaExcepcion $r): array
    {
        return [
            'id' => $r->id,
            'codigo' => $r->codigo,
            'tipo' => $r->tipo,
            'descripcion' => $r->descripcion,
            'parametros' => (object) ($r->parametros ?? []),
            'condicion_texto' => self::condicionTexto($r),
            'evaluable' => isset(MotorExcepciones::EVALUABLES[$r->tipo]),
            'severidad' => $r->severidad,
            'rol_notificar' => $r->rol_notificar,
            'responsable' => $r->responsable ? ['id' => $r->responsable->id, 'nombre' => $r->responsable->name] : null,
            'activa' => (bool) $r->activa,
            'excepciones_abiertas' => (int) ($r->abiertas_count ?? 0),
        ];
    }
}
