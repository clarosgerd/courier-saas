<?php

namespace App\Support\Etiquetas;

use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-28 Activos: impresoras, lectores, celulares, balanzas y tabletas.
 *
 * Estados: Disponible, Asignado (a un mensajero), En reparación, Perdido y Baja; cada cambio queda en
 * el historial (fecha, quién y observación). MSG-22: si el mensajero reporta su impresora perdida o
 * dañada, se registra en la impresora que tiene asignada; su pedido de repuesto le llega al supervisor
 * con la ubicación y se atiende asignándole otra.
 */
class Activos
{
    public const TIPOS = ['IMPRESORA' => 'Impresora', 'LECTOR' => 'Lector', 'CELULAR' => 'Celular', 'BALANZA' => 'Balanza', 'TABLETA' => 'Tableta'];

    public function crear(array $d, User $u): object
    {
        if (DB::table('activo')->where('tipo', $d['tipo'])->where('serie', $d['serie'])->exists()) {
            throw ValidationException::withMessages(['serie' => 'Ya hay un activo de ese tipo con ese número de serie.']);
        }
        $id = DB::table('activo')->insertGetId([...collect($d)->only(['tipo', 'marca', 'modelo', 'serie', 'sucursal_id', 'costo', 'comprado_en', 'notas'])->all(),
            'es_repuesto' => (bool) ($d['es_repuesto'] ?? false), 'created_at' => now()->format('Y-m-d H:i:s')]);
        $this->movimiento($id, 'ALTA', null, 'Alta del activo', $u);

        return $this->obtener($id);
    }

    public function actualizar(int $id, array $d): object
    {
        $this->obtener($id);
        DB::table('activo')->where('id', $id)->update(collect($d)->only(['marca', 'modelo', 'sucursal_id', 'es_repuesto', 'costo', 'comprado_en', 'notas'])->all());

        return $this->obtener($id);
    }

    /** Asignar a un mensajero (atiende su pedido de repuesto, si lo había). */
    public function asignar(int $id, int $userId, ?string $obs, User $u): object
    {
        $a = $this->obtener($id);
        $a->estado === 'DISPONIBLE' ?: throw ValidationException::withMessages(['activo' => 'Solo se asigna un activo disponible.']);

        return DB::transaction(function () use ($a, $userId, $obs, $u) {
            DB::table('activo')->where('id', $a->id)->update(['estado' => 'ASIGNADO', 'user_id' => $userId]);
            $this->movimiento($a->id, 'ASIGNACION', $userId, $obs, $u);
            if ($a->tipo === 'IMPRESORA') {
                DB::table('solicitud_impresora')->where('user_id', $userId)->where('estado', 'PENDIENTE')
                    ->update(['estado' => 'ATENDIDA', 'activo_id' => $a->id, 'atendida_por' => $u->id, 'atendida_en' => now()->format('Y-m-d H:i:s')]);
            }

            return $this->obtener($a->id);
        });
    }

    /** Recibir la devolución (también vuelve de reparación). */
    public function devolver(int $id, ?string $obs, User $u): object
    {
        $a = $this->obtener($id);
        in_array($a->estado, ['ASIGNADO', 'EN_REPARACION', 'PERDIDO'], true) ?: throw ValidationException::withMessages(['activo' => 'El activo no está asignado, en reparación ni perdido.']);
        DB::table('activo')->where('id', $id)->update(['estado' => 'DISPONIBLE', 'user_id' => null]);
        $this->movimiento($id, 'DEVOLUCION', $a->user_id, $obs, $u);

        return $this->obtener($id);
    }

    public function reparacion(int $id, ?string $obs, User $u): object
    {
        $a = $this->obtener($id);
        in_array($a->estado, ['DISPONIBLE', 'ASIGNADO'], true) ?: throw ValidationException::withMessages(['activo' => 'Ese activo no se puede mandar a reparación.']);
        DB::table('activo')->where('id', $id)->update(['estado' => 'EN_REPARACION', 'user_id' => null]);
        $this->movimiento($id, 'REPARACION', $a->user_id, $obs, $u);

        return $this->obtener($id);
    }

    public function perdida(int $id, ?string $obs, ?User $u): object
    {
        $a = $this->obtener($id);
        in_array($a->estado, ['DISPONIBLE', 'ASIGNADO'], true) ?: throw ValidationException::withMessages(['activo' => 'Ese activo ya está perdido o dado de baja.']);
        DB::table('activo')->where('id', $id)->update(['estado' => 'PERDIDO', 'user_id' => null]);
        $this->movimiento($id, 'PERDIDA', $a->user_id, $obs, $u);

        return $this->obtener($id);
    }

    public function baja(int $id, ?string $obs, User $u): object
    {
        $a = $this->obtener($id);
        $a->estado !== 'BAJA' ?: throw ValidationException::withMessages(['activo' => 'El activo ya está dado de baja.']);
        DB::table('activo')->where('id', $id)->update(['estado' => 'BAJA', 'user_id' => null]);
        $this->movimiento($id, 'BAJA', $a->user_id, $obs, $u);

        return $this->obtener($id);
    }

    /**
     * MSG-22: el mensajero no puede imprimir. Pérdida o daño se registran en la impresora que tiene
     * asignada; con `repuesto`, queda el pedido para el supervisor (uno pendiente por mensajero).
     */
    public function reportarImpresora(User $m, string $motivo, bool $repuesto, ?float $lat, ?float $lng): array
    {
        return DB::transaction(function () use ($m, $motivo, $repuesto, $lat, $lng) {
            $impresora = DB::table('activo')->where('tipo', 'IMPRESORA')->where('estado', 'ASIGNADO')->where('user_id', $m->id)->first();
            if ($impresora && $motivo === 'PERDIDA') {
                $this->perdida($impresora->id, 'Reportada por el mensajero desde la app (MSG-22).', $m);
            } elseif ($impresora && $motivo === 'DANADA') {
                $this->reparacion($impresora->id, 'Dañada, reportada por el mensajero desde la app (MSG-22).', $m);
            }
            $solicitud = null;
            if ($repuesto) {
                $solicitud = DB::table('solicitud_impresora')->where('user_id', $m->id)->where('estado', 'PENDIENTE')->first();
                if (! $solicitud) {
                    $id = DB::table('solicitud_impresora')->insertGetId(['user_id' => $m->id, 'motivo' => $motivo, 'lat' => $lat, 'lng' => $lng, 'created_at' => now()->format('Y-m-d H:i:s')]);
                    $solicitud = DB::table('solicitud_impresora')->find($id);
                }
            }

            return ['impresora' => $impresora ? $this->json($this->obtener($impresora->id)) : null, 'solicitud' => $solicitud ? $this->solicitudJson($solicitud) : null];
        });
    }

    /**
     * Por mensajero y mes: etiquetas escritas a mano, stickers del kit usados y equipos perdidos; e
     * impresoras de repuesto disponibles por sucursal (alerta si una no tiene).
     */
    public function indicador(string $mes): array
    {
        $desde = "{$mes}-01";
        $hasta = date('Y-m-d', strtotime("{$desde} +1 month"));
        $porUsuario = fn ($q, $col, $fecha) => $q->where($fecha, '>=', $desde)->where($fecha, '<', $hasta)->selectRaw("{$col} as uid, count(*) n")->groupBy($col)->pluck('n', 'uid');
        $manuales = $porUsuario(DB::table('etiqueta_manual'), 'user_id', 'creada_en');
        $kit = $porUsuario(DB::table('etiqueta_uso')->where('estado', 'USADA'), 'usado_por', 'usado_en');
        $perdidos = $porUsuario(DB::table('activo_movimiento')->where('tipo', 'PERDIDA'), 'user_id', 'ocurrido_en');
        $ids = $manuales->keys()->merge($kit->keys())->merge($perdidos->keys())->filter()->unique();
        $nombres = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');

        $repuestos = DB::table('branches')->where('activa', true)->whereNotIn('tipo', ['WAREHOUSE'])->orderBy('name')->get(['id', 'name'])
            ->map(function ($s) {
                $n = DB::table('activo')->where('tipo', 'IMPRESORA')->where('es_repuesto', true)->where('estado', 'DISPONIBLE')->where('sucursal_id', $s->id)->count();

                return ['sucursal_id' => $s->id, 'sucursal' => $s->name, 'impresoras_repuesto' => $n, 'alerta' => $n === 0];
            })->values();

        return [
            'mes' => $mes,
            'por_mensajero' => $ids->map(fn ($id) => ['user_id' => (int) $id, 'nombre' => $nombres[$id] ?? null, 'etiquetas_a_mano' => (int) ($manuales[$id] ?? 0),
                'stickers_kit' => (int) ($kit[$id] ?? 0), 'equipos_perdidos' => (int) ($perdidos[$id] ?? 0)])->sortByDesc('etiquetas_a_mano')->values(),
            'repuestos_por_sucursal' => $repuestos,
            'solicitudes_pendientes' => DB::table('solicitud_impresora')->where('estado', 'PENDIENTE')->count(),
        ];
    }

    public function obtener(int $id): object
    {
        return DB::table('activo')->find($id) ?? abort(404);
    }

    public function json(object $a, bool $detalle = false): array
    {
        return [
            'id' => $a->id, 'tipo' => $a->tipo, 'tipo_nombre' => self::TIPOS[$a->tipo] ?? $a->tipo, 'marca' => $a->marca, 'modelo' => $a->modelo, 'serie' => $a->serie,
            'estado' => $a->estado, 'asignado_a' => $a->user_id ? ['id' => $a->user_id, 'nombre' => DB::table('users')->where('id', $a->user_id)->value('name')] : null,
            'sucursal' => $a->sucursal_id ? ['id' => $a->sucursal_id, 'nombre' => DB::table('branches')->where('id', $a->sucursal_id)->value('name')] : null,
            'es_repuesto' => (bool) $a->es_repuesto,
            ...($detalle ? [
                'costo' => $a->costo !== null ? (float) $a->costo : null, 'comprado_en' => $a->comprado_en, 'notas' => $a->notas,
                'historial' => DB::table('activo_movimiento as m')->leftJoin('users as u', 'u.id', '=', 'm.user_id')->leftJoin('users as r', 'r.id', '=', 'm.registrado_por')
                    ->where('m.activo_id', $a->id)->orderByDesc('m.id')->get(['m.tipo', 'm.observacion', 'm.ocurrido_en', 'u.name as mensajero', 'r.name as registrado_por'])
                    ->map(fn ($m) => ['tipo' => $m->tipo, 'fecha' => Calendario::local($m->ocurrido_en), 'mensajero' => $m->mensajero, 'registrado_por' => $m->registrado_por, 'observacion' => $m->observacion])->values(),
            ] : []),
        ];
    }

    public function solicitudJson(object $s): array
    {
        return ['id' => $s->id, 'mensajero' => ['id' => $s->user_id, 'nombre' => DB::table('users')->where('id', $s->user_id)->value('name')],
            'motivo' => $s->motivo, 'motivo_nombre' => EtiquetasManuales::MOTIVOS[$s->motivo] ?? $s->motivo,
            'ubicacion' => $s->lat !== null ? ['lat' => (float) $s->lat, 'lng' => (float) $s->lng] : null,
            'estado' => $s->estado, 'creada_en' => Calendario::local($s->created_at), 'activo_id' => $s->activo_id];
    }

    private function movimiento(int $activoId, string $tipo, ?int $userId, ?string $obs, ?User $u): void
    {
        DB::table('activo_movimiento')->insert(['activo_id' => $activoId, 'tipo' => $tipo, 'user_id' => $userId, 'observacion' => $obs,
            'registrado_por' => $u?->id, 'ocurrido_en' => now()->format('Y-m-d H:i:s')]);
    }
}
