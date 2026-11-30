<?php

namespace App\Support\Air;

use App\Models\Contenedor;
use App\Models\Excepcion;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\User;
use App\Models\Vuelo;
use App\Models\VueloReserva;
use App\Support\Log\AlmacenLog;
use App\Support\Notificaciones\NotificadorGuia;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageAIR · AIR-07 Llegadas: vuelos que despegaron hacia el aeropuerto y su recepción.
 *
 * "Arribó": el vuelo pasa a ARRIBADO y cada pieza embarcada a ARR. Recepción por lectura (como la
 * física de LOG-10): se lee cada pieza, o el código del ULD para recibir todo lo que trae; la pieza
 * queda en el almacén del aeropuerto (ALD) y, cuando están todas las de una AWB, sale el WhatsApp
 * LLEGADA_AEROPUERTO al consignatario y empieza a correr el almacenaje. Cerrar la recepción deja lo
 * no leído como faltante, con su excepción.
 */
class LlegadasAereas
{
    public function __construct(private AlmacenLog $almacen, private NotificadorGuia $notificador) {}

    /** Vuelos hacia el aeropuerto: en el aire o arribados en los últimos 3 días. */
    public function lista(int $sucursalId): array
    {
        return Vuelo::where('destino_id', $sucursalId)->whereIn('estado', ['DESPEGADO', 'ARRIBADO'])
            ->where('fecha', '>=', now()->setTimezone(VuelosAereos::ZONA)->subDays(3)->toDateString())
            ->orderBy('salida_prog')->get()
            ->map(fn (Vuelo $v) => VuelosAereos::resumen($v) + ['recepcion' => $this->totales($v)])->values()->all();
    }

    public function arribo(Vuelo $v, ?string $llegadaReal, User $user): array
    {
        return DB::transaction(function () use ($v, $llegadaReal, $user) {
            $v = Vuelo::lockForUpdate()->findOrFail($v->id);
            if ($v->estado !== 'DESPEGADO') {
                throw ValidationException::withMessages(['vuelo' => "El vuelo {$v->numero_vuelo} está {$v->estado}: solo arriba uno que despegó."]);
            }
            foreach ($this->piezas($v) as $p) {
                $this->almacen->evento($p, 'ARR', $v->destino_id, $user, "Llegó en el vuelo {$v->numero_vuelo}");
            }
            $v->update(['estado' => 'ARRIBADO', 'llegada_real' => VuelosAereos::aUtc($llegadaReal) ?? now()->format('Y-m-d H:i:s')]);

            return $this->recepcion($v->refresh());
        });
    }

    /** Esperado, leído y faltante por AWB. */
    public function recepcion(Vuelo $v): array
    {
        $piezas = $this->piezas($v);
        $awbs = $piezas->groupBy('guia_id')->map(fn (Collection $ps) => [
            'guia_id' => $ps->first()->guia_id, 'awb' => AceptacionAerea::awb($ps->first()->guia), 'consignatario' => $ps->first()->guia->destinatario['nombre'] ?? null,
            'esperadas' => $ps->count(), 'recibidas' => $ps->filter(fn ($p) => $this->recibida($p))->count(),
            'piezas' => $ps->map(fn (Pieza $p) => ['codigo' => $p->codigo, 'recibida' => $this->recibida($p), 'estado' => $p->estado])->values(),
        ])->sortBy('awb')->values();

        return ['vuelo' => VuelosAereos::resumen($v), 'cerrada_en' => VuelosAereos::iso($v, 'recepcion_cerrada_en'), 'totales' => $this->totales($v, $piezas), 'awb' => $awbs];
    }

    /** Leer una pieza o un ULD del vuelo. */
    public function leer(Vuelo $v, string $codigo, User $user): array
    {
        if ($v->estado !== 'ARRIBADO') {
            throw ValidationException::withMessages(['vuelo' => 'Primero marcá el arribo del vuelo.']);
        }
        if ($v->getRawOriginal('recepcion_cerrada_en')) {
            throw ValidationException::withMessages(['vuelo' => 'La recepción del vuelo ya se cerró.']);
        }
        $codigo = trim($codigo);
        $uld = Contenedor::where('vuelo_id', $v->id)->where('tipo', 'ULD')->whereRaw('upper(codigo) = upper(?)', [$codigo])->first();
        if ($uld) {
            $leidas = Pieza::with('guia')->where('contenedor_id', $uld->id)->get()->reject(fn ($p) => $this->recibida($p));
            $completas = DB::transaction(function () use ($v, $leidas, $codigo, $uld, $user) {
                $c = $leidas->map(fn (Pieza $p) => $this->recibir($v, $p, $codigo, $user))->filter()->values();
                $uld->update(['estado' => 'DESCONSOLIDADO']);

                return $c;
            });
            $this->avisar($completas);

            return ['resultado' => 'OK', 'mensaje' => "ULD {$uld->codigo}: {$leidas->count()} piezas recibidas.", 'awb_completas' => $completas->map(fn ($g) => AceptacionAerea::awb($g)),
                'totales' => $this->totales($v)];
        }
        $pieza = Pieza::with('guia')->where('codigo', $codigo)->first();
        $rechazo = function (string $resultado, string $mensaje, ?Pieza $p = null) use ($v, $codigo, $user) {
            $this->almacen->registrar($user, $v->destino_id, 'LLEGADA', $codigo, $resultado, null, $p, null, $mensaje);
            throw ValidationException::withMessages(['codigo' => $mensaje]);
        };
        if (! $pieza) {
            $rechazo('DESCONOCIDA', 'Código desconocido.');
        }
        if (! VueloReserva::where('vuelo_id', $v->id)->where('guia_id', $pieza->guia_id)->where('estado', 'EMBARCADA')->exists()) {
            $rechazo('AJENA', "La pieza {$pieza->codigo} no vino en el vuelo {$v->numero_vuelo}.", $pieza);
        }
        if ($this->recibida($pieza)) {
            return ['resultado' => 'DUPLICADA', 'mensaje' => "La pieza {$pieza->codigo} ya estaba recibida.", 'awb_completas' => [], 'totales' => $this->totales($v)];
        }
        $completa = DB::transaction(fn () => $this->recibir($v, $pieza, $codigo, $user));
        $this->avisar(collect([$completa])->filter());

        return ['resultado' => 'OK', 'mensaje' => "Pieza {$pieza->codigo} recibida.", 'awb_completas' => $completa ? [AceptacionAerea::awb($completa)] : [],
            'totales' => $this->totales($v)];
    }

    /** Cerrar la recepción: lo no leído queda faltante (una excepción por pieza). */
    public function cerrar(Vuelo $v, User $user): array
    {
        if ($v->estado !== 'ARRIBADO' || $v->getRawOriginal('recepcion_cerrada_en')) {
            throw ValidationException::withMessages(['vuelo' => 'La recepción no está abierta.']);
        }
        $faltantes = $this->piezas($v)->reject(fn ($p) => $this->recibida($p))->values();
        DB::transaction(function () use ($v, $faltantes, $user) {
            foreach ($faltantes as $p) {
                Excepcion::create(['tipo' => 'FALTANTE_MANIFIESTO', 'severidad' => 'ALTA', 'guia_id' => $p->guia_id, 'pieza_id' => $p->id, 'sucursal_id' => $v->destino_id,
                    'detalle' => "Pieza {$p->codigo} (AWB ".AceptacionAerea::awb($p->guia).") no llegó en el vuelo {$v->numero_vuelo}.", 'estado' => 'ABIERTA', 'detectada_en' => now()]);
            }
            $v->update(['recepcion_cerrada_en' => now()->format('Y-m-d H:i:s'), 'recepcion_cerrada_por' => $user->id]);
        });

        return $this->recepcion($v->refresh()) + ['faltantes' => $faltantes->pluck('codigo')->values()];
    }

    /** @return Collection<int, Pieza> piezas de las AWB embarcadas en el vuelo */
    private function piezas(Vuelo $v): Collection
    {
        $guias = VueloReserva::where('vuelo_id', $v->id)->where('estado', 'EMBARCADA')->pluck('guia_id');

        return Pieza::with('guia')->whereIn('guia_id', $guias)->orderBy('codigo')->get();
    }

    private function recibida(Pieza $p): bool
    {
        return ! in_array($p->estado, ['VUE', 'ARR'], true);
    }

    private function totales(Vuelo $v, ?Collection $piezas = null): array
    {
        $piezas ??= $this->piezas($v);
        $recibidas = $piezas->filter(fn ($p) => $this->recibida($p))->count();

        return ['esperadas' => $piezas->count(), 'recibidas' => $recibidas, 'faltan' => $piezas->count() - $recibidas];
    }

    /** Recibe la pieza; devuelve la guía si con esta quedó completa. */
    private function recibir(Vuelo $v, Pieza $p, string $codigo, User $user): ?Guia
    {
        if ($p->contenedor_id) {
            DB::table('contenedor_pieza')->where('contenedor_id', $p->contenedor_id)->where('pieza_id', $p->id)->update(['retirada_en' => now()->format('Y-m-d H:i:s')]);
            $p->update(['contenedor_id' => null]);
        }
        $this->almacen->registrar($user, $v->destino_id, 'LLEGADA', $codigo, 'OK', null, $p, null, "Vuelo {$v->numero_vuelo}");
        $this->almacen->evento($p, 'ALD', $v->destino_id, $user, "Recibida en {$this->almacen->abreviatura($v->destino_id)} (vuelo {$v->numero_vuelo})");
        $g = $p->guia->fresh();

        return $g->estado === 'ALD' ? $g : null;
    }

    /** WhatsApp LLEGADA_AEROPUERTO al consignatario de cada AWB que quedó completa. */
    private function avisar(Collection $guias): void
    {
        foreach ($guias as $g) {
            $this->notificador->notificar($g, 'LLEGADA_AEROPUERTO');
        }
    }
}
