<?php

namespace App\Support\Mensajero;

use App\Actions\DeclararArqueoAction;
use App\Models\Arqueo;
use App\Models\Excepcion;
use App\Models\Jornada;
use App\Models\Lectura;
use App\Models\Pieza;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Calendario\Calendario;
use App\Support\Log\AlmacenLog;
use App\Support\Log\Minidespachos;
use App\Support\Log\RecojosLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-16 Cierre de jornada.
 *
 * 1. Pendientes: piezas que vuelven a la oficina (no entregadas: en ruta o con intento fallido) y las
 *    recogidas hoy.
 * 2. Descarga: el mensajero arma el minidespacho de recolección leyendo cada pieza ("8 de 9"), con
 *    observaciones por pieza; la oficina lo recibe en la playa de descarga (LOG-19), y recién ahí las
 *    piezas vuelven al almacén.
 * 3. Efectivo: lo cobrado en efectivo por concepto, lo que entrega (por denominación) y la diferencia;
 *    queda "Esperando confirmación de caja" (arqueo DECLARADO) hasta que el cajero lo confirma.
 * 4. Vehículo: kilometraje final y foto del tablero.
 *
 * "Cerrar jornada": las piezas no leídas piden motivo (excepción en LOG-02), las paradas no visitadas
 * salen de la ruta, los recojos sin atender vuelven a la bolsa y la ruta se cierra. Responde el
 * resumen del día.
 */
class CierreJornada
{
    public const DENOMINACIONES = ['200', '100', '50', '20', '10', 'monedas'];

    public function __construct(private AlmacenLog $almacen, private RecojosLog $recojos) {}

    public function jornada(User $u): Jornada
    {
        return Jornada::where('user_id', $u->id)->where('estado', 'ABIERTA')->latest('id')->first()
            ?? throw ValidationException::withMessages(['jornada' => 'No tenés una jornada abierta.']);
    }

    /** Piezas que tiene que dejar en la oficina: las no entregadas de sus rutas y las recogidas de la jornada. */
    public function aDescargar(Jornada $j): Collection
    {
        $rutas = DB::table('ruta')->where('jornada_id', $j->id)->pluck('id');
        $entregas = Tarea::whereIn('ruta_id', $rutas)->where('tipo', 'ENTREGA')->pluck('guia_id');
        $recojos = DB::table('tarea')->join('solicitud_recojo_guia as sg', 'sg.solicitud_id', '=', 'tarea.solicitud_id')
            ->where('tarea.user_id', $j->user_id)->where('tarea.tipo', 'RECOJO')->where('tarea.estado', 'COMPLETADA')
            ->where('tarea.atendida_en', '>=', $j->getRawOriginal('inicio'))->pluck('sg.guia_id');

        return Pieza::with('guia:id,numero,destinatario,sucursal_origen_id,sucursal_destino_id')
            ->where(fn ($q) => $q->whereIn('guia_id', $entregas)->whereIn('estado', ['RUT', 'NEN']))
            ->orWhere(fn ($q) => $q->whereIn('guia_id', $recojos)->where('estado', 'REC'))
            ->orderBy('codigo')->get()
            ->map(fn (Pieza $p) => $p->setAttribute('motivo_vuelta', $p->estado === 'REC' ? 'RECOJO' : 'NO_ENTREGADA'));
    }

    /** El minidespacho de recolección de la jornada. */
    public function acta(Jornada $j): ?object
    {
        return DB::table('minidespacho')->where('jornada_id', $j->id)->where('tipo', 'RECOLECCION')->where('estado', '<>', 'ANULADO')->first();
    }

    public function estado(Jornada $j): array
    {
        $acta = $this->acta($j);
        $leidas = $acta ? $this->leidas($acta) : [];
        $piezas = $this->aDescargar($j);
        $esperadas = $piezas->count();
        $efectivo = DB::table('pago')->where('jornada_id', $j->id)->where('estado', 'CONFIRMADO')
            ->groupBy('medio', 'concepto')->selectRaw('medio, concepto, sum(importe) as total')->get();
        $porConcepto = fn ($medio) => $efectivo->where('medio', $medio)->mapWithKeys(fn ($r) => [$r->concepto => round((float) $r->total, 2)])->all();
        $totalEfectivo = round((float) $efectivo->where('medio', 'EFECTIVO')->sum('total'), 2);

        return [
            'jornada' => ['id' => $j->id, 'fecha' => $j->fecha?->toDateString(), 'estado' => $j->estado, 'km_inicio' => $j->km_inicio, 'vehiculo_id' => $j->vehiculo_id],
            /** Paso 1. */
            'pendientes' => [
                'no_entregadas' => $this->grupos($piezas->where('motivo_vuelta', 'NO_ENTREGADA'), $leidas),
                'recogidas' => $this->grupos($piezas->where('motivo_vuelta', 'RECOJO'), $leidas),
                'tareas_sin_atender' => Tarea::where('user_id', $j->user_id)->whereIn('estado', TareasMensajero::ACTIVA)
                    ->where(fn ($q) => $q->whereIn('ruta_id', DB::table('ruta')->where('jornada_id', $j->id)->select('id'))->orWhere('tipo', 'RECOJO'))->count(),
            ],
            /** Paso 2: "8 de 9". */
            'descarga' => ['minidespacho_id' => $acta?->id, 'numero' => $acta ? Minidespachos::codigo($acta) : null, 'estado' => $acta?->estado,
                'esperadas' => $esperadas, 'leidas' => count($leidas), 'texto' => count($leidas)." de {$esperadas}"],
            /** Paso 3: por concepto (FLETE = envíos cobrados, COD = contra entrega). */
            'efectivo' => ['por_concepto' => $porConcepto('EFECTIVO'), 'total' => $totalEfectivo, 'qr' => $porConcepto('QR'), 'denominaciones' => self::DENOMINACIONES],
        ];
    }

    /** @return array{resultado: string, mensaje: string} */
    public function leer(Jornada $j, User $u, string $codigo, ?string $observacion = null): array
    {
        $acta = $this->acta($j) ?? $this->abrirActa($j, $u);
        if ($acta->estado !== 'EN_PREPARACION') {
            throw ValidationException::withMessages(['acta' => 'La descarga ya se cerró.']);
        }
        $codigo = trim($codigo);
        $pieza = Pieza::with('guia')->leida($codigo)->first();
        $esperada = $pieza && $this->aDescargar($j)->contains('id', $pieza->id);
        $resultado = match (true) {
            ! $pieza => 'DESCONOCIDA',
            in_array($pieza->id, $this->leidas($acta), true) => 'DUPLICADA',
            ! $esperada => 'AJENA',
            default => 'OK',
        };
        DB::transaction(function () use ($j, $u, $acta, $pieza, $codigo, $resultado, $observacion) {
            Lectura::create(['tipo' => 'DESCARGA_VEHICULO', 'pieza_id' => $pieza?->id, 'minidespacho_id' => $acta->id, 'user_id' => $u->id,
                'codigo_leido' => mb_substr($codigo, 0, 40), 'resultado' => $resultado, 'leido_en' => now()->format('Y-m-d H:i:s'), 'sucursal_id' => $j->sucursal_id]);
            if ($resultado === 'OK') {
                DB::table('minidespacho_item')->insert(['minidespacho_id' => $acta->id, 'pieza_id' => $pieza->id, 'agregado_en' => now()->format('Y-m-d H:i:s'),
                    'observacion' => $observacion, 'observado_por' => $observacion ? $u->id : null]);
            }
        });

        return ['resultado' => $resultado, 'mensaje' => match ($resultado) {
            'OK' => 'OK', 'DUPLICADA' => 'Ya leída', 'AJENA' => 'No está entre lo que tenés que dejar', default => 'Código desconocido',
        }];
    }

    /**
     * "Cerrar jornada".
     *
     * @param  array<string, string>  $faltantes  pieza_id => motivo
     * @param  array{km_fin: int, importe_entregado?: ?float, denominaciones?: ?array, observaciones?: ?string}  $d
     */
    public function cerrar(Jornada $j, User $u, array $d, array $faltantes, ?UploadedFile $fotoTablero): array
    {
        if ($j->km_inicio !== null && $d['km_fin'] < $j->km_inicio) {
            throw ValidationException::withMessages(['km_fin' => "Arrancaste con {$j->km_inicio} km: el final no puede ser menor."]);
        }
        $acta = $this->acta($j);
        $leidas = $acta ? $this->leidas($acta) : [];
        $sinLeer = $this->aDescargar($j)->reject(fn ($p) => in_array($p->id, $leidas, true));
        if ($falta = $sinLeer->reject(fn ($p) => isset($faltantes[$p->id]))->pluck('codigo')->all()) {
            throw ValidationException::withMessages(['faltantes' => 'Leé o indicá el motivo de: '.implode(', ', $falta).'.']);
        }
        $entregado = isset($d['denominaciones']) ? $this->sumar($d['denominaciones']) : ($d['importe_entregado'] ?? null);
        if ($entregado === null) {
            throw ValidationException::withMessages(['importe_entregado' => 'Indicá el efectivo que entregás (o las denominaciones).']);
        }

        return DB::transaction(function () use ($j, $u, $d, $faltantes, $fotoTablero, $acta, $sinLeer, $entregado) {
            $acta ??= $this->abrirActa($j, $u);
            $detalle = [];
            foreach ($sinLeer as $p) {
                $detalle[] = ['pieza_id' => $p->id, 'codigo' => $p->codigo, 'motivo' => $faltantes[$p->id]];
                Excepcion::create(['tipo' => 'SIN_LECTURA', 'severidad' => 'ALTA', 'guia_id' => $p->guia_id, 'pieza_id' => $p->id, 'sucursal_id' => $j->sucursal_id,
                    'estado' => 'ABIERTA', 'detectada_en' => now(), 'detalle' => "Pieza {$p->codigo}: no se descargó al cerrar la jornada de {$u->name} ({$faltantes[$p->id]})."]);
            }
            // El minidespacho de recolección queda listo para que la oficina lo reciba (LOG-19).
            DB::table('minidespacho')->where('id', $acta->id)->update(['estado' => 'LISTO', 'preparado_por' => $u->id, 'preparado_en' => now()->format('Y-m-d H:i:s'),
                'observaciones' => $detalle ? 'No descargadas: '.collect($detalle)->map(fn ($x) => "{$x['codigo']} ({$x['motivo']})")->implode(', ') : null]);

            // Lo que no se atendió: las entregas salen de la ruta; los recojos vuelven a la bolsa.
            $rutas = DB::table('ruta')->where('jornada_id', $j->id)->pluck('id');
            Tarea::whereIn('ruta_id', $rutas)->whereIn('estado', TareasMensajero::ACTIVA)
                ->update(['estado' => 'CANCELADA', 'observaciones' => 'NO_VISITADA', 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
            foreach (Tarea::where('user_id', $u->id)->where('tipo', 'RECOJO')->whereIn('estado', TareasMensajero::ACTIVA)->pluck('solicitud_id') as $sol) {
                $this->recojos->desasignar(SolicitudRecojo::findOrFail($sol));
            }
            DB::table('ruta')->whereIn('id', $rutas)->update(['estado' => 'CERRADA']);

            $j->update(['km_fin' => $d['km_fin'], 'foto_km_fin_path' => $fotoTablero?->store("flota/{$j->vehiculo_id}/tablero", 'local')]);
            $arqueo = app(DeclararArqueoAction::class)->handle($j->fresh(), [
                'importe_entregado' => $entregado, 'denominaciones' => $d['denominaciones'] ?? null, 'observaciones' => $d['observaciones'] ?? null,
            ]);
            DB::table('minidespacho')->where('id', $acta->id)->update(['arqueo_id' => $arqueo->id]);

            return $this->resumen($j->fresh(), $arqueo);
        });
    }

    /** Resumen del día (al cerrar). */
    public function resumen(Jornada $j, ?Arqueo $arqueo): array
    {
        $rutas = DB::table('ruta')->where('jornada_id', $j->id)->pluck('id');
        $entregas = Tarea::whereIn('ruta_id', $rutas)->where('tipo', 'ENTREGA');
        $recojos = Tarea::where('user_id', $j->user_id)->where('tipo', 'RECOJO')->where('atendida_en', '>=', $j->getRawOriginal('inicio'));

        return [
            'entregas' => (clone $entregas)->where('estado', 'COMPLETADA')->count(), 'fallidas' => (clone $entregas)->where('estado', 'FALLIDA')->count(),
            'recojos' => (clone $recojos)->where('estado', 'COMPLETADA')->count(),
            'km' => $j->km_inicio !== null && $j->km_fin !== null ? $j->km_fin - $j->km_inicio : null,
            'efectivo' => $arqueo ? [
                'esperado' => (float) $arqueo->importe_esperado, 'entregado' => (float) $arqueo->importe_entregado, 'diferencia' => (float) $arqueo->diferencia,
                /** DECLARADO = "Esperando confirmación de caja"; después CONFIRMADO o CON_DIFERENCIA. */
                'estado' => $arqueo->estado,
            ] : null,
            /** Puntaje (MSG-17, F2). */
            'puntaje' => null,
        ];
    }

    private function abrirActa(Jornada $j, User $u): object
    {
        $id = DB::table('minidespacho')->insertGetId(['tipo' => 'RECOLECCION', 'sucursal_id' => $j->sucursal_id, 'user_id' => $j->user_id, 'vehiculo_id' => $j->vehiculo_id,
            'jornada_id' => $j->id, 'ruta_id' => DB::table('ruta')->where('jornada_id', $j->id)->latest('id')->value('id'),
            'fecha' => $j->fecha?->toDateString() ?? Calendario::hoy(), 'created_at' => now()->format('Y-m-d H:i:s')]);

        return DB::table('minidespacho')->find($id);
    }

    /** @return list<string> */
    private function leidas(object $acta): array
    {
        return DB::table('minidespacho_item')->where('minidespacho_id', $acta->id)->pluck('pieza_id')->all();
    }

    private function grupos(Collection $piezas, array $leidas): array
    {
        return $piezas->groupBy('guia_id')->map(fn ($g) => [
            'guia' => $g->first()->guia->numero, 'destinatario' => $g->first()->guia->destinatario['nombre'] ?? null,
            'piezas' => $g->map(fn ($p) => ['id' => $p->id, 'codigo' => $p->codigo, 'estado' => $p->estado, 'descargada' => in_array($p->id, $leidas, true)])->values()->all(),
        ])->values()->all();
    }

    /** Total por denominación: {"200": 1, "50": 2, "monedas": 3.5}. */
    private function sumar(array $den): float
    {
        $total = 0.0;
        foreach ($den as $valor => $cantidad) {
            $total += $valor === 'monedas' ? (float) $cantidad : (float) $valor * (int) $cantidad;
        }

        return round($total, 2);
    }
}
