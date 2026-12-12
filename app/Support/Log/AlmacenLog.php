<?php

namespace App\Support\Log;

use App\Events\GuiaStatusChanged;
use App\Models\Branch;
use App\Models\Contenedor;
use App\Models\Guia;
use App\Models\GuiaTramo;
use App\Models\Lectura;
use App\Models\Pieza;
use App\Models\UbicacionAlmacen;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * StageLOG · LOG-06 Lecturas de almacén (y la base de LOG-08 Consolidación).
 *
 * Modos:
 * - LLEGADA: la pieza entra al almacén de la sucursal. Evento ALO en el origen, HUB en un hub de su
 *   plan de tramos, ALD en el destino (si ya está en ese estado, no se repite).
 * - UBICAR: primero se lee la ubicación (A-03-2), después las piezas; cada una queda en esa
 *   ubicación (si todavía no había llegado, también se registra la llegada).
 * - SALIDA: sale del almacén (a reparto o a un despacho): deja su ubicación.
 *
 * Resultado de cada lectura: OK, AJENA (no es de esta sucursal: ni origen, ni destino, ni un hub de
 * su camino; o ya está entregada o anulada), DUPLICADA (ya leída en este modo en la sesión) o
 * DESCONOCIDA (el código no existe). Toda lectura queda registrada.
 */
class AlmacenLog
{
    public const MODOS = ['LLEGADA' => 'LLEGADA', 'UBICAR' => 'UBICACION', 'SALIDA' => 'SALIDA'];

    /**
     * @return array{resultado: string, mensaje: string, lectura_id: string|null, sesion: string, pieza: array|null, ubicacion: array|null}
     */
    public function leer(User $user, int $sucursalId, string $modo, string $codigo, ?string $sesion, ?int $ubicacionId): array
    {
        $sesion ??= (string) Str::uuid();
        $codigo = trim($codigo);
        $tipo = self::MODOS[$modo];

        // Modo Ubicar: leer una ubicación la deja activa para las piezas siguientes.
        if ($modo === 'UBICAR' && ($u = $this->ubicacionPorCodigo($sucursalId, $codigo))) {
            return ['resultado' => 'UBICACION', 'mensaje' => "Ubicación {$u->codigo}: ahora leé las piezas.", 'lectura_id' => null, 'sesion' => $sesion,
                'pieza' => null, 'ubicacion' => ['id' => $u->id, 'codigo' => $u->codigo]];
        }
        $pieza = Pieza::with('guia')->leida($codigo)->first();
        $ubicacion = $ubicacionId ? UbicacionAlmacen::with('almacen:id,sucursal_id')->find($ubicacionId) : null;

        if (! $pieza) {
            $l = $this->registrar($user, $sucursalId, $tipo, $codigo, 'DESCONOCIDA', $sesion, null, null, 'El código no corresponde a ninguna pieza.');

            return ['resultado' => 'DESCONOCIDA', 'mensaje' => 'Código desconocido.', 'lectura_id' => $l->id, 'sesion' => $sesion, 'pieza' => null, 'ubicacion' => null];
        }
        if ($modo === 'UBICAR' && (! $ubicacion || $ubicacion->almacen?->sucursal_id !== $sucursalId)) {
            return ['resultado' => 'SIN_UBICACION', 'mensaje' => 'Primero leé la ubicación (estante) de esta sucursal.', 'lectura_id' => null, 'sesion' => $sesion,
                'pieza' => $this->piezaJson($pieza), 'ubicacion' => null];
        }

        $ajena = $this->motivoAjena($pieza, $sucursalId);
        $duplicada = ! $ajena && Lectura::where('sesion', $sesion)->where('pieza_id', $pieza->id)->where('tipo', $tipo)->where('resultado', 'OK')
            ->when($modo === 'UBICAR', fn ($q) => $q->where('ubicacion_id', $ubicacion->id))->exists();
        $resultado = $ajena ? 'AJENA' : ($duplicada ? 'DUPLICADA' : 'OK');

        $l = null;
        DB::transaction(function () use ($user, $sucursalId, $modo, $tipo, $codigo, $resultado, $sesion, $pieza, $ubicacion, $ajena, &$l) {
            $l = $this->registrar($user, $sucursalId, $tipo, $codigo, $resultado, $sesion, $pieza, $modo === 'UBICAR' ? $ubicacion : null, $ajena);
            if ($resultado !== 'OK') {
                return;
            }
            if ($modo !== 'SALIDA') {
                $this->llegada($pieza, $sucursalId, $user);
            }
            if ($modo === 'UBICAR') {
                $pieza->update(['ubicacion_id' => $ubicacion->id]);
            }
            if ($modo === 'SALIDA') {
                $pieza->update(['ubicacion_id' => null]);
            }
        });

        return [
            'resultado' => $resultado,
            'mensaje' => match ($resultado) {
                'AJENA' => $ajena,
                'DUPLICADA' => 'Ya la leíste en esta sesión.',
                default => match ($modo) {
                    'LLEGADA' => 'Recibida en el almacén.', 'UBICAR' => "Ubicada en {$ubicacion->codigo}.", default => 'Salida del almacén.',
                },
            },
            'lectura_id' => $l->id,
            'sesion' => $sesion,
            'pieza' => $this->piezaJson($pieza->fresh(['guia', 'ubicacion'])),
            'ubicacion' => $modo === 'UBICAR' ? ['id' => $ubicacion->id, 'codigo' => $ubicacion->codigo] : null,
        ];
    }

    /** Lista de la sesión (la más reciente primero). */
    public function sesion(string $sesion): array
    {
        return Lectura::with(['pieza.guia:id,numero,sucursal_destino_id,codigo_ruteo', 'pieza.guia.sucursalDestino:id,abreviatura', 'ubicacion:id,codigo'])
            ->where('sesion', $sesion)->orderByDesc('leido_en')->orderByDesc('id')->limit(500)->get()
            ->map(fn (Lectura $l) => [
                'id' => $l->id, 'tipo' => $l->tipo, 'resultado' => $l->resultado, 'codigo' => $l->codigo_leido, 'detalle' => $l->detalle,
                'leido_en' => Calendario::local($l->getRawOriginal('leido_en'), 'Y-m-d H:i:s'),
                'pieza' => $l->pieza?->codigo, 'guia' => $l->pieza?->guia?->numero,
                'destino' => $l->pieza?->guia?->sucursalDestino?->abreviatura, 'codigo_ruteo' => $l->pieza?->guia?->codigo_ruteo,
                'ubicacion' => $l->ubicacion?->codigo,
            ])->values()->all();
    }

    /**
     * Por qué la pieza no es de esta sucursal (null si lo es): origen, destino o un nodo de su plan de tramos.
     */
    public function motivoAjena(Pieza $pieza, int $sucursalId): ?string
    {
        $g = $pieza->guia;
        if (in_array($g->estado, ['ENT', 'ANU'], true) || in_array($pieza->estado, ['ENT', 'ANU'], true)) {
            return 'La guía '.$g->numero.' ya está '.($g->estado === 'ANU' ? 'anulada' : 'entregada').'.';
        }
        if (in_array($sucursalId, [$g->sucursal_origen_id, $g->sucursal_destino_id], true)
            || GuiaTramo::where('guia_id', $g->id)->whereIn('estado', ['PLANIFICADO', 'EN_CURSO', 'COMPLETADO'])
                ->where(fn ($q) => $q->where('sucursal_desde_id', $sucursalId)->orWhere('sucursal_hasta_id', $sucursalId))->exists()) {
            return null;
        }

        return 'Esta pieza no es de esta sucursal: va a '.$this->abreviatura($g->sucursal_destino_id).'.';
    }

    /**
     * Próxima sucursal de la pieza desde `$desde`: el destino de su tramo pendiente que sale de ahí, o el
     * destino final si no hay plan de tramos.
     */
    public function proximoNodo(Guia $g, int $desde): ?int
    {
        if ($desde === $g->sucursal_destino_id) {
            return null;
        }

        return GuiaTramo::where('guia_id', $g->id)->where('estado', 'PLANIFICADO')->where('sucursal_desde_id', $desde)->orderBy('orden')->value('sucursal_hasta_id')
            ?? $g->sucursal_destino_id;
    }

    /** Estado de la pieza en el almacén de esta sucursal: ALO (origen), ALD (destino) o HUB. */
    public function estadoEnAlmacen(Guia $g, int $sucursalId): string
    {
        return match (true) {
            $sucursalId === $g->sucursal_destino_id && $sucursalId !== $g->sucursal_origen_id => 'ALD',
            $sucursalId === $g->sucursal_origen_id => 'ALO',
            default => 'HUB',
        };
    }

    /**
     * Evento de tracking de una pieza. La guía pasa al estado cuando todas sus piezas lo alcanzan
     * (aviso de cambio de estado a quien corresponda).
     */
    public function evento(Pieza $pieza, string $estado, int $sucursalId, User $user, string $descripcion): void
    {
        $g = $pieza->guia;
        $g->eventos()->create(['pieza_id' => $pieza->id, 'estado' => $estado, 'ocurrido_en' => now(), 'user_id' => $user->id,
            'sucursal_id' => $sucursalId, 'descripcion' => $descripcion]);
        $anterior = $g->estado;
        if ($anterior !== $estado && ! Pieza::where('guia_id', $g->id)->where('estado', '<>', $estado)->exists()) {
            $g->update(['estado' => $estado]);
            GuiaStatusChanged::dispatch($g->fresh(), $anterior);
        }
    }

    public function contenedorPorCodigo(string $codigo): ?Contenedor
    {
        return Contenedor::whereRaw('upper(codigo) = upper(?)', [trim($codigo)])->first();
    }

    public function abreviatura(?int $sucursalId): ?string
    {
        return $sucursalId ? Branch::whereKey($sucursalId)->value('abreviatura') ?? Branch::whereKey($sucursalId)->value('name') : null;
    }

    public function registrar(User $user, int $sucursalId, string $tipo, string $codigo, string $resultado, ?string $sesion,
        ?Pieza $pieza, ?UbicacionAlmacen $ubicacion, ?string $detalle, ?int $contenedorId = null): Lectura
    {
        return Lectura::create([
            'tipo' => $tipo, 'pieza_id' => $pieza?->id, 'contenedor_id' => $contenedorId, 'almacen_id' => $ubicacion?->almacen_id, 'ubicacion_id' => $ubicacion?->id,
            'user_id' => $user->id, 'codigo_leido' => mb_substr($codigo, 0, 40), 'resultado' => $resultado, 'leido_en' => now()->format('Y-m-d H:i:s'),
            'sesion' => $sesion, 'sucursal_id' => $sucursalId, 'detalle' => $detalle ? mb_substr($detalle, 0, 200) : null,
        ]);
    }

    public function piezaJson(Pieza $p): array
    {
        $g = $p->guia;

        return [
            'id' => $p->id, 'codigo' => $p->codigo, 'nro' => $p->nro_pieza, 'de' => (int) $g->total_piezas, 'estado' => $p->estado,
            'peso_kg' => $p->peso_kg !== null ? (float) $p->peso_kg : null,
            'tipo_envio' => $p->tipo_envio, 'categoria' => $p->categoria,
            'guia' => ['id' => $g->id, 'numero' => $g->numero, 'destino' => $this->abreviatura($g->sucursal_destino_id), 'codigo_ruteo' => $g->codigo_ruteo],
            'ubicacion' => $p->ubicacion_id ? UbicacionAlmacen::whereKey($p->ubicacion_id)->value('codigo') : null,
            'contenedor' => $p->contenedor_id ? Contenedor::whereKey($p->contenedor_id)->value('codigo') : null,
        ];
    }

    /** Llegada al almacén: el evento del estado de esta sucursal, si todavía no lo tenía. */
    public function llegada(Pieza $pieza, int $sucursalId, User $user): void
    {
        $estado = $this->estadoEnAlmacen($pieza->guia, $sucursalId);
        if ($pieza->estado !== $estado && ! in_array($pieza->estado, ['CON'], true)) {
            $this->evento($pieza, $estado, $sucursalId, $user, 'Lectura de llegada al almacén');
            $pieza->refresh();
        }
    }

    private function ubicacionPorCodigo(int $sucursalId, string $codigo): ?UbicacionAlmacen
    {
        return UbicacionAlmacen::whereRaw('upper(ubicacion_almacen.codigo) = upper(?)', [$codigo])->where('ubicacion_almacen.activa', true)
            ->whereHas('almacen', fn ($q) => $q->where('sucursal_id', $sucursalId))->first();
    }
}
