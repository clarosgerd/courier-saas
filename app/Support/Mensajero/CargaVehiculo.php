<?php

namespace App\Support\Mensajero;

use App\Models\Excepcion;
use App\Models\Lectura;
use App\Models\Pieza;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Log\AlmacenLog;
use App\Support\Notificaciones\AvisoDosParadas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-05 Carga del vehículo (acta de carga, `acta_vehiculo` tipo CARGA).
 *
 * El mensajero lee cada pieza de su ruta del día antes de salir: OK, "No es de tu ruta" (AJENA),
 * "Ya leída" (DUPLICADA) o DESCONOCIDA; progreso "12 de 15 piezas cargadas" y pendientes por parada.
 * "Salir a ruta": las que faltan piden motivo (NO_ENCONTRADA, DANADA, MANANA); las cargadas pasan a
 * RUT, la ruta a EN_CURSO; las que quedan para mañana salen de la ruta; no encontradas y dañadas
 * generan excepción (LOG-02) y el acta queda "Con diferencia". El operador la confirma en StageLOG.
 */
class CargaVehiculo
{
    public const MOTIVOS = ['NO_ENCONTRADA' => 'No la encontré', 'DANADA' => 'Dañada', 'MANANA' => 'La dejo para mañana'];

    public function __construct(private AlmacenLog $almacen) {}

    /** El acta de carga abierta de la ruta (la crea con lo esperado si no existe). */
    public function acta(Ruta $ruta, User $u): object
    {
        $acta = DB::table('acta_vehiculo')->where('ruta_id', $ruta->id)->where('tipo', 'CARGA')->latest('id')->first();
        if ($acta) {
            return $acta;
        }
        $jornada = DB::table('jornada')->where('user_id', $u->id)->where('estado', 'ABIERTA')->latest('id')->value('id');
        if (! $jornada) {
            throw ValidationException::withMessages(['jornada' => 'Iniciá la jornada antes de cargar el vehículo.']);
        }
        $id = DB::table('acta_vehiculo')->insertGetId(['tipo' => 'CARGA', 'jornada_id' => $jornada, 'ruta_id' => $ruta->id, 'user_id' => $u->id,
            'piezas_esperadas' => $this->esperadas($ruta)->count(), 'piezas_leidas' => 0, 'estado' => 'ABIERTA', 'created_at' => now()->format('Y-m-d H:i:s')]);

        return DB::table('acta_vehiculo')->find($id);
    }

    /** Piezas de las paradas pendientes de la ruta. */
    public function esperadas(Ruta $ruta): Collection
    {
        return Pieza::with('guia:id,numero,destinatario')->whereIn('guia_id', Tarea::where('ruta_id', $ruta->id)->where('tipo', 'ENTREGA')
            ->whereIn('estado', ['PENDIENTE', 'ASIGNADA'])->select('guia_id'))->orderBy('codigo')->get();
    }

    /** @return list<string> ids de piezas ya leídas OK en el acta */
    public function leidas(object $acta): array
    {
        return Lectura::where('acta_id', $acta->id)->where('resultado', 'OK')->whereNotNull('pieza_id')->distinct()->pluck('pieza_id')->all();
    }

    public function estado(Ruta $ruta, object $acta): array
    {
        $leidas = $this->leidas($acta);
        $esperadas = $this->esperadas($ruta);
        $orden = Tarea::where('ruta_id', $ruta->id)->where('tipo', 'ENTREGA')->pluck('orden', 'guia_id');
        $pendientes = $esperadas->reject(fn ($p) => in_array($p->id, $leidas, true));

        return [
            'acta_id' => $acta->id, 'estado' => $acta->estado,
            'esperadas' => (int) $acta->piezas_esperadas, 'cargadas' => count($leidas),
            'texto' => count($leidas).' de '.$acta->piezas_esperadas.' piezas cargadas',
            /** Pendientes agrupadas por parada (orden de la ruta). */
            'pendientes' => $pendientes->groupBy('guia_id')->map(fn ($g, $guiaId) => [
                'orden' => $orden[$guiaId] ?? null, 'guia' => $g->first()->guia->numero, 'destinatario' => $g->first()->guia->destinatario['nombre'] ?? null,
                'piezas' => $g->map(fn ($p) => ['id' => $p->id, 'codigo' => $p->codigo])->values()->all(),
            ])->sortBy('orden')->values()->all(),
            'puede_salir' => $acta->estado === 'ABIERTA',
            'confirmado_mensajero_en' => $acta->confirmado_mensajero_en ? substr((string) $acta->confirmado_mensajero_en, 0, 16) : null,
            'confirmado_operador_en' => $acta->confirmado_operador_en ? substr((string) $acta->confirmado_operador_en, 0, 16) : null,
        ];
    }

    /** @return array{resultado: string, mensaje: string} */
    public function leer(Ruta $ruta, object $acta, User $u, string $codigo): array
    {
        if ($acta->estado !== 'ABIERTA') {
            throw ValidationException::withMessages(['acta' => 'La carga ya se cerró: saliste a ruta.']);
        }
        $codigo = trim($codigo);
        $pieza = Pieza::where('codigo', $codigo)->first();
        $esperada = $pieza && $this->esperadas($ruta)->contains('id', $pieza->id);
        $resultado = match (true) {
            ! $pieza => 'DESCONOCIDA',
            ! $esperada => 'AJENA',
            in_array($pieza->id, $this->leidas($acta), true) => 'DUPLICADA',
            default => 'OK',
        };
        Lectura::create(['tipo' => 'CARGA_VEHICULO', 'pieza_id' => $pieza?->id, 'ruta_id' => $ruta->id, 'acta_id' => $acta->id, 'user_id' => $u->id,
            'codigo_leido' => mb_substr($codigo, 0, 40), 'resultado' => $resultado, 'leido_en' => now()->format('Y-m-d H:i:s'), 'sucursal_id' => $ruta->sucursal_id]);
        if ($resultado === 'OK') {
            DB::table('acta_vehiculo')->where('id', $acta->id)->update(['piezas_leidas' => count($this->leidas($acta))]);
        }

        return ['resultado' => $resultado, 'mensaje' => match ($resultado) {
            'OK' => 'OK', 'AJENA' => 'No es de tu ruta', 'DUPLICADA' => 'Ya leída', default => 'Código desconocido',
        }];
    }

    /**
     * "Salir a ruta". `$faltantes`: [pieza_id => motivo] para cada pieza no leída.
     */
    public function salir(Ruta $ruta, object $acta, User $u, array $faltantes): void
    {
        if ($acta->estado !== 'ABIERTA') {
            throw ValidationException::withMessages(['acta' => 'Ya saliste a ruta.']);
        }
        $leidas = $this->leidas($acta);
        $pendientes = $this->esperadas($ruta)->reject(fn ($p) => in_array($p->id, $leidas, true));
        $sinMotivo = $pendientes->reject(fn ($p) => isset($faltantes[$p->id]));
        if ($sinMotivo->isNotEmpty()) {
            throw ValidationException::withMessages(['faltantes' => 'Indicá el motivo de las piezas que no cargaste: '.$sinMotivo->pluck('codigo')->implode(', ').'.']);
        }

        DB::transaction(function () use ($ruta, $acta, $u, $leidas, $pendientes, $faltantes) {
            foreach (Pieza::with('guia')->whereIn('id', $leidas)->get() as $p) {
                $this->almacen->evento($p, 'RUT', $ruta->sucursal_id, $u, 'Cargada en el vehículo: en ruta de entrega');
            }
            $detalle = [];
            foreach ($pendientes as $p) {
                $motivo = $faltantes[$p->id];
                $detalle[] = ['pieza_id' => $p->id, 'codigo' => $p->codigo, 'motivo' => $motivo];
                if ($motivo === 'MANANA') {
                    continue;
                }
                Excepcion::create([
                    'tipo' => $motivo === 'DANADA' ? 'DANO' : 'SIN_LECTURA', 'severidad' => 'ALTA', 'guia_id' => $p->guia_id, 'pieza_id' => $p->id,
                    'sucursal_id' => $ruta->sucursal_id, 'estado' => 'ABIERTA', 'detectada_en' => now(),
                    'detalle' => "Pieza {$p->codigo}: ".mb_strtolower(self::MOTIVOS[$motivo])." al cargar el vehículo de {$u->name} (acta {$acta->id}).",
                ]);
            }
            // Paradas que se quedan sin ninguna pieza cargada: salen de la ruta (mañana se vuelven a planificar).
            foreach (collect($detalle)->groupBy(fn ($x) => Pieza::whereKey($x['pieza_id'])->value('guia_id')) as $guiaId => $items) {
                if (! Pieza::where('guia_id', $guiaId)->whereIn('id', $leidas)->exists()) {
                    $motivo = $items->contains('motivo', 'MANANA') ? 'POSPUESTA' : 'NO_CARGADA';
                    Tarea::where('ruta_id', $ruta->id)->where('guia_id', $guiaId)->whereIn('estado', ['PENDIENTE', 'ASIGNADA'])
                        ->update(['estado' => 'CANCELADA', 'observaciones' => $motivo, 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
                }
            }
            Tarea::where('ruta_id', $ruta->id)->whereIn('estado', ['PENDIENTE', 'ASIGNADA'])->update(['estado' => 'EN_CAMINO']);
            $ruta->update(['estado' => 'EN_CURSO']);
            DB::table('acta_vehiculo')->where('id', $acta->id)->update([
                'piezas_leidas' => count($leidas), 'faltantes' => $detalle ? json_encode($detalle) : null,
                'estado' => $detalle ? 'CON_DIFERENCIA' : 'CERRADA', 'confirmado_mensajero_en' => now()->format('Y-m-d H:i:s'),
            ]);
        });
        // ADM-15: aviso "A 2 paradas" a quien queda tercero en la ruta.
        app(AvisoDosParadas::class)->evaluar($ruta->id);
    }
}
