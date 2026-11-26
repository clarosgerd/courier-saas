<?php

namespace App\Http\Controllers\StageCli;

use App\Models\Direccion;
use App\Models\RecojoHorarioEspecial;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use App\Models\VentanaRecojo;
use App\Support\Cli\PreGuiaCliente;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageCLI · CLI-10 Mis recojos: los que se crearon al confirmar las pre-guías (ya no se piden
 * aparte). Pestañas Próximos, Programados (recojos fijos del courier) e Historial.
 *
 * - Cambiar horario: con las mismas reglas que el paso 1 de la pre-guía.
 * - Cancelar: sus guías vuelven a borrador (pre-guía sin recojo).
 * - Horario especial: fuera de sus ventanas, queda "Esperando aprobación" de la empresa.
 * - Reprogramar un recojo fallido: uno nuevo con las mismas guías.
 */
#[Group('CLI-10 Mis recojos', weight: 10)]
class RecojosController extends CliController
{
    private const ACTIVOS = ['PUBLICADA', 'ACEPTADA', 'ASIGNADA', 'EN_CURSO'];

    private const NOMBRES = [
        'PUBLICADA' => 'Por recoger', 'ACEPTADA' => 'Por recoger', 'ASIGNADA' => 'Por recoger',
        'EN_CURSO' => 'Mensajero en camino', 'RECOGIDA' => 'Recogido', 'FALLIDA' => 'Fallido', 'CANCELADA' => 'Cancelado',
    ];

    public function __construct(private PreGuiaCliente $preguias) {}

    public function index(Request $request): JsonResponse
    {
        $cliente = $this->cliente($request);
        $base = fn () => SolicitudRecojo::with(['direccion', 'guias:id,numero,total_piezas,estado', 'aceptadaPor:id,name'])
            ->where('cliente_id', $cliente->id);

        return response()->json(['data' => [
            'proximos' => $base()->whereIn('estado', self::ACTIVOS)->where('origen', '<>', 'PROGRAMADO')->orderBy('ventana_desde')->get()->map(fn ($r) => $this->json($r))->values(),
            /** Recojos fijos asignados por el courier: las ventanas y los próximos ya generados. */
            'programados' => [
                'ventanas' => VentanaRecojo::with('direccion:id,alias,calle,numero')->where('cliente_id', $cliente->id)->where('tipo', 'FIJO')->where('activa', true)
                    ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', today()->toDateString()))->get()
                    ->map(fn (VentanaRecojo $v) => [
                        'id' => $v->id, 'dias_semana' => $v->dias_semana,
                        'hora_desde' => substr((string) $v->hora_desde, 0, 5), 'hora_hasta' => substr((string) $v->hora_hasta, 0, 5),
                        'direccion' => $v->direccion ? ['id' => $v->direccion->id, 'alias' => $v->direccion->alias, 'texto' => trim($v->direccion->calle.' '.$v->direccion->numero)] : null,
                    ])->values(),
                'proximos' => $base()->whereIn('estado', self::ACTIVOS)->where('origen', 'PROGRAMADO')->orderBy('ventana_desde')->limit(20)->get()->map(fn ($r) => $this->json($r))->values(),
            ],
            'historial' => $base()->whereNotIn('estado', self::ACTIVOS)->orderByDesc('ventana_desde')->limit(50)->get()->map(fn ($r) => $this->json($r))->values(),
        ]]);
    }

    /** Cambiar horario (fecha y horario de `GET /cli/recojo/opciones`). */
    public function update(Request $request, int $recojo): JsonResponse
    {
        $r = $this->delCliente($request, $recojo);
        $d = $request->validate(['fecha' => ['required', 'date_format:Y-m-d'], 'desde' => ['required', 'date_format:H:i'], 'hasta' => ['required', 'date_format:H:i', 'after:desde']]);
        $this->exigirModificable($r);
        $this->exigirHorario($request, $r->direccion, $d);

        $this->guardarSql(fn () => $r->update([
            'ventana_desde' => "{$d['fecha']} {$d['desde']}:00", 'ventana_hasta' => "{$d['fecha']} {$d['hasta']}:00",
            // Otro horario: vuelve a la bolsa para que lo tome un mensajero.
            'estado' => 'PUBLICADA', 'aceptada_por' => null, 'aceptada_en' => null,
        ]));

        return response()->json(['data' => $this->json($r->fresh(['direccion', 'guias', 'aceptadaPor']))]);
    }

    /** Cancelar el recojo: sus guías vuelven a borrador. */
    public function cancelar(Request $request, int $recojo): JsonResponse
    {
        $r = $this->delCliente($request, $recojo);
        $this->exigirModificable($r);

        DB::transaction(function () use ($r, $request) {
            foreach ($r->guias()->get() as $g) {
                if ($g->estado === 'RAS') {
                    foreach ($g->piezas()->pluck('id') as $piezaId) {
                        $g->eventos()->create(['pieza_id' => $piezaId, 'estado' => 'PRE', 'ocurrido_en' => now(), 'user_id' => $request->user()->id,
                            'descripcion' => 'Recojo cancelado por el cliente']);
                    }
                    $g->update(['estado' => 'PRE']);
                }
            }
            DB::table('solicitud_recojo_guia')->where('solicitud_id', $r->id)->delete();
            $r->update(['estado' => 'CANCELADA']);
            RecojoHorarioEspecial::where('solicitud_id', $r->id)->where('estado', 'PENDIENTE')->update(['estado' => 'CANCELADO']);
        });

        return response()->json(['data' => $this->json($r->fresh(['direccion', 'guias', 'aceptadaPor']))]);
    }

    /** "Pedir horario especial" fuera de las ventanas asignadas: lo aprueba la empresa. */
    public function horarioEspecial(Request $request, int $recojo): JsonResponse
    {
        $r = $this->delCliente($request, $recojo);
        $d = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'], 'desde' => ['required', 'date_format:H:i'],
            'hasta' => ['required', 'date_format:H:i', 'after:desde'], 'motivo' => ['nullable', 'string', 'max:300'],
        ]);
        $this->exigirModificable($r);
        if (RecojoHorarioEspecial::where('solicitud_id', $r->id)->where('estado', 'PENDIENTE')->exists()) {
            throw ValidationException::withMessages(['recojo' => 'Ya pediste un horario especial para este recojo: está esperando aprobación.']);
        }
        RecojoHorarioEspecial::create([
            'solicitud_id' => $r->id, 'desde' => "{$d['fecha']} {$d['desde']}:00", 'hasta' => "{$d['fecha']} {$d['hasta']}:00",
            'motivo' => $d['motivo'] ?? null, 'pedido_por' => $this->clienteUsuario($request)->id,
        ]);

        return response()->json(['data' => $this->json($r->fresh(['direccion', 'guias', 'aceptadaPor']))], 201);
    }

    /** Reprogramar un recojo fallido: uno nuevo, con las mismas guías, en el horario elegido. */
    public function reprogramar(Request $request, int $recojo): JsonResponse
    {
        $r = $this->delCliente($request, $recojo);
        $d = $request->validate(['fecha' => ['required', 'date_format:Y-m-d'], 'desde' => ['required', 'date_format:H:i'], 'hasta' => ['required', 'date_format:H:i', 'after:desde']]);
        if ($r->estado !== 'FALLIDA') {
            throw ValidationException::withMessages(['recojo' => 'Solo se reprograma un recojo fallido.']);
        }
        $this->exigirHorario($request, $r->direccion, $d);

        $nuevo = $this->guardarSql(fn () => DB::transaction(function () use ($r, $d) {
            $nuevo = SolicitudRecojo::create([
                'cliente_id' => $r->cliente_id, 'direccion_id' => $r->direccion_id, 'sucursal_id' => $r->sucursal_id,
                'ventana_desde' => "{$d['fecha']} {$d['desde']}:00", 'ventana_hasta' => "{$d['fecha']} {$d['hasta']}:00",
                'piezas_estimadas' => $r->piezas_estimadas, 'observaciones' => $r->observaciones, 'origen' => 'CLIENTE',
            ]);
            $guias = DB::table('solicitud_recojo_guia')->where('solicitud_id', $r->id)->pluck('guia_id');
            DB::table('solicitud_recojo_guia')->insert($guias->map(fn ($g) => ['solicitud_id' => $nuevo->id, 'guia_id' => $g])->all());

            return $nuevo;
        }));

        return response()->json(['data' => $this->json($nuevo->fresh(['direccion', 'guias', 'aceptadaPor']))], 201);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function json(SolicitudRecojo $r): array
    {
        $especial = RecojoHorarioEspecial::where('solicitud_id', $r->id)->latest('id')->first();
        $tarea = Tarea::with('user:id,name')->where('solicitud_id', $r->id)->latest('id')->first();
        $d = $r->direccion;

        return [
            'id' => $r->id,
            'direccion' => $d ? ['id' => $d->id, 'alias' => $d->alias, 'texto' => trim($d->calle.' '.$d->numero)] : null,
            'desde' => substr((string) $r->getRawOriginal('ventana_desde'), 0, 16),
            'hasta' => substr((string) $r->getRawOriginal('ventana_hasta'), 0, 16),
            'estado' => ['codigo' => $r->estado, 'nombre' => self::NOMBRES[$r->estado] ?? $r->estado],
            'programado' => $r->origen === 'PROGRAMADO',
            'guias' => $r->guias->map(fn ($g) => ['id' => $g->id, 'numero' => $g->numero, 'piezas' => (int) $g->total_piezas])->values(),
            'piezas' => (int) $r->guias->sum('total_piezas'),
            /** Cuando ya lo tomó un mensajero. */
            'mensajero' => $tarea?->user?->name ?? $r->aceptadaPor?->name,
            /** Motivo del fallo (botón "Reprogramar"). */
            'motivo_fallo' => $r->estado === 'FALLIDA' ? $tarea?->observaciones : null,
            /** El último pedido de horario especial: PENDIENTE ("Esperando aprobación"), APROBADO o RECHAZADO. */
            'horario_especial' => $especial ? [
                'estado' => $especial->estado,
                'desde' => substr((string) $especial->getRawOriginal('desde'), 0, 16), 'hasta' => substr((string) $especial->getRawOriginal('hasta'), 0, 16),
                'respuesta' => $especial->respuesta,
            ] : null,
            'acciones' => [
                'cambiar_horario' => in_array($r->estado, ['PUBLICADA', 'ACEPTADA', 'ASIGNADA'], true),
                'cancelar' => in_array($r->estado, ['PUBLICADA', 'ACEPTADA', 'ASIGNADA'], true),
                'reprogramar' => $r->estado === 'FALLIDA',
            ],
        ];
    }

    private function delCliente(Request $request, int $id): SolicitudRecojo
    {
        return SolicitudRecojo::with('direccion')->where('cliente_id', $this->cliente($request)->id)->findOrFail($id);
    }

    private function exigirModificable(SolicitudRecojo $r): void
    {
        if (! in_array($r->estado, ['PUBLICADA', 'ACEPTADA', 'ASIGNADA'], true)) {
            throw ValidationException::withMessages(['recojo' => 'Este recojo ya no se puede cambiar (está '.mb_strtolower(self::NOMBRES[$r->estado] ?? $r->estado).').']);
        }
    }

    /** El horario tiene que ser uno de los que se ofrecen ese día para esa dirección. */
    private function exigirHorario(Request $request, ?Direccion $direccion, array $d): void
    {
        $primera = $this->preguias->primeraFecha();
        if ($d['fecha'] < $primera['fecha']) {
            throw ValidationException::withMessages(['fecha' => $primera['motivo'] ?? 'Esa fecha ya pasó.']);
        }
        $ofrecido = $direccion && collect($this->preguias->opcionesRecojo($this->cliente($request), $direccion, $d['fecha'])['horarios'])
            ->contains(fn ($h) => $h['desde'] <= $d['desde'] && $h['hasta'] >= $d['hasta']);
        if (! $ofrecido) {
            throw ValidationException::withMessages(['desde' => 'Ese horario no está disponible para recojo ese día. Si lo necesitás, pedí un horario especial.']);
        }
    }

    /** Reglas que vive la base (trigger de ventanas): 422 con su mensaje. */
    private function guardarSql(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'P0001') && preg_match('/ERROR:\s+(.+?)(\n|CONTEXT|\(SQL)/s', $e->getMessage(), $m)) {
                throw ValidationException::withMessages(['desde' => trim($m[1])]);
            }
            throw $e;
        }
    }
}
