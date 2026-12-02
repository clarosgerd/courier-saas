<?php

namespace App\Support\Log;

use App\Models\Contenedor;
use App\Models\Itinerario;
use App\Models\Pieza;
use App\Models\RangoNumeracion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-08 Consolidación: sacas, bultos y pallets por destino o próximo hub.
 *
 * - Nuevo contenedor (tipo, destino): código `{destino}-{S|B|P|U|C}-{número}` con la numeración
 *   CONTENEDOR de la sucursal.
 * - Leer una pieza: tiene que estar en esta sucursal y su próximo tramo tiene que ir al destino del
 *   contenedor; si no, alerta "Esta pieza va a SRE por el hub CBB; no corresponde a esta saca"
 *   (se puede forzar). Evento CON y lectura CONSOLIDACION.
 * - Quitar: vuelve al almacén (ALO / HUB / ALD). Cerrar: precinto y peso; listo para despachar.
 */
class Consolidacion
{
    private const LETRA = ['SACA' => 'S', 'BULTO' => 'B', 'PALLET' => 'P', 'ULD' => 'U', 'CARRO' => 'C'];

    public function __construct(private AlmacenLog $almacen, private RedTramos $red) {}

    public function crear(int $origenId, int $destinoId, string $tipo, User $user): Contenedor
    {
        if ($origenId === $destinoId) {
            throw ValidationException::withMessages(['sucursal_destino_id' => 'El destino tiene que ser otra sucursal.']);
        }
        $numero = RangoNumeracion::reservarNumero('CONTENEDOR', $origenId);
        $codigo = ($this->almacen->abreviatura($destinoId) ?? 'X').'-'.self::LETRA[$tipo].'-'.str_pad((string) $numero, 6, '0', STR_PAD_LEFT);

        return Contenedor::create(['codigo' => mb_strtoupper($codigo), 'tipo' => $tipo, 'sucursal_origen_id' => $origenId,
            'sucursal_destino_id' => $destinoId, 'created_by' => $user->id]);
    }

    /**
     * @return array{resultado: string, mensaje: string, pieza: array|null}
     */
    public function agregar(Contenedor $c, string $codigo, User $user, bool $forzar): array
    {
        $this->exigirAbierto($c);
        $pieza = Pieza::with('guia')->leida($codigo)->first();
        if (! $pieza) {
            $this->almacen->registrar($user, $c->sucursal_origen_id, 'CONSOLIDACION', $codigo, 'DESCONOCIDA', null, null, null, 'El código no corresponde a ninguna pieza.', $c->id);
            throw ValidationException::withMessages(['codigo' => 'Código desconocido.']);
        }
        $pieza->exigirEtiqueta();
        if ($pieza->contenedor_id === $c->id) {
            return ['resultado' => 'DUPLICADA', 'mensaje' => 'Ya está en este contenedor.', 'pieza' => $this->almacen->piezaJson($pieza)];
        }
        if ($ajena = $this->almacen->motivoAjena($pieza, $c->sucursal_origen_id)) {
            $this->almacen->registrar($user, $c->sucursal_origen_id, 'CONSOLIDACION', $codigo, 'AJENA', null, $pieza, null, $ajena, $c->id);
            throw ValidationException::withMessages(['codigo' => $ajena]);
        }
        if ($pieza->contenedor_id && ($otro = Contenedor::find($pieza->contenedor_id)) && in_array($otro->estado, ['ABIERTO', 'CERRADO'], true)) {
            throw ValidationException::withMessages(['codigo' => "La pieza ya está en {$otro->codigo}: quitala de ahí primero."]);
        }
        $g = $pieza->guia;
        $proximo = $this->almacen->proximoNodo($g, $c->sucursal_origen_id);
        if ($proximo !== $c->sucursal_destino_id && ! $forzar) {
            $destino = $this->almacen->abreviatura($g->sucursal_destino_id);
            $mensaje = $proximo === null ? "Esta pieza ya está en su destino ({$destino}); no corresponde a este contenedor."
                : "Esta pieza va a {$destino}".($proximo !== $g->sucursal_destino_id ? ' por el hub '.$this->almacen->abreviatura($proximo) : '').'; no corresponde a este contenedor.';
            $this->almacen->registrar($user, $c->sucursal_origen_id, 'CONSOLIDACION', $codigo, 'AJENA', null, $pieza, null, $mensaje, $c->id);
            abort(response()->json(['message' => $mensaje, 'codigo' => 'NO_CORRESPONDE', 'errors' => ['codigo' => [$mensaje]],
                'proximo_destino' => $this->almacen->abreviatura($proximo)], 422));
        }

        DB::transaction(function () use ($c, $pieza, $user, $codigo) {
            DB::table('contenedor_pieza')->upsert([['contenedor_id' => $c->id, 'pieza_id' => $pieza->id, 'agregada_en' => now()->format('Y-m-d H:i:s'), 'retirada_en' => null]],
                ['contenedor_id', 'pieza_id'], ['agregada_en', 'retirada_en']);
            $pieza->update(['contenedor_id' => $c->id, 'ubicacion_id' => null]);
            $this->almacen->registrar($user, $c->sucursal_origen_id, 'CONSOLIDACION', $codigo, 'OK', null, $pieza, null, null, $c->id);
            $this->almacen->evento($pieza, 'CON', $c->sucursal_origen_id, $user, "Consolidada en {$c->codigo}");
        });

        return ['resultado' => 'OK', 'mensaje' => "Agregada a {$c->codigo}.", 'pieza' => $this->almacen->piezaJson($pieza->fresh('guia'))];
    }

    public function quitar(Contenedor $c, Pieza $pieza, User $user): void
    {
        $this->exigirAbierto($c);
        if ($pieza->contenedor_id !== $c->id) {
            throw ValidationException::withMessages(['pieza' => 'La pieza no está en este contenedor.']);
        }
        DB::transaction(function () use ($c, $pieza, $user) {
            DB::table('contenedor_pieza')->where('contenedor_id', $c->id)->where('pieza_id', $pieza->id)->update(['retirada_en' => now()->format('Y-m-d H:i:s')]);
            $pieza->update(['contenedor_id' => null]);
            $this->almacen->registrar($user, $c->sucursal_origen_id, 'DESCONSOLIDACION', $pieza->codigo, 'OK', null, $pieza, null, "Quitada de {$c->codigo}", $c->id);
            $this->almacen->evento($pieza, $this->almacen->estadoEnAlmacen($pieza->guia, $c->sucursal_origen_id), $c->sucursal_origen_id, $user, "Quitada de {$c->codigo}");
        });
    }

    public function cerrar(Contenedor $c, ?string $precinto, ?float $peso): void
    {
        $this->exigirAbierto($c);
        if (! $this->piezas($c)->exists()) {
            throw ValidationException::withMessages(['contenedor' => 'El contenedor está vacío.']);
        }
        $c->update(['estado' => 'CERRADO', 'precinto' => $precinto, 'peso_kg' => $peso ?? $this->peso($c), 'cerrado_en' => now()->format('Y-m-d H:i:s')]);
    }

    /** Piezas que están hoy en el contenedor. */
    public function piezas(Contenedor $c)
    {
        return Pieza::where('contenedor_id', $c->id);
    }

    public function peso(Contenedor $c): float
    {
        return round((float) $this->piezas($c)->sum('peso_kg'), 2);
    }

    /** Próximo corte del transporte de la sucursal al destino del contenedor (hora de La Paz). */
    public function proximoCorte(Contenedor $c): ?array
    {
        $ahora = now()->setTimezone(RedTramos::ZONA);
        $mejor = null;
        foreach (Itinerario::with('transportista:id,nombre')->where('activo', true)->where('sucursal_origen_id', $c->sucursal_origen_id)
            ->where('sucursal_destino_id', $c->sucursal_destino_id)->get() as $i) {
            $salida = $this->red->proximaSalida($i, $ahora);
            if ($salida && (! $mejor || $salida->lt($mejor['salida']))) {
                $mejor = ['salida' => $salida, 'corte' => $salida->copy()->setTimeFromTimeString($i->hora_corte), 'itinerario' => $i];
            }
        }

        return $mejor ? [
            'itinerario_id' => $mejor['itinerario']->id, 'transportista' => $mejor['itinerario']->transportista?->nombre,
            'salida' => $mejor['salida']->format('Y-m-d H:i'), 'corte' => $mejor['corte']->format('Y-m-d H:i'),
            'minutos_para_corte' => (int) floor(($mejor['corte']->getTimestamp() - $ahora->getTimestamp()) / 60),
        ] : null;
    }

    private function exigirAbierto(Contenedor $c): void
    {
        if ($c->estado !== 'ABIERTO') {
            throw ValidationException::withMessages(['contenedor' => "El contenedor {$c->codigo} está ".mb_strtolower($c->estado).'.']);
        }
    }
}
