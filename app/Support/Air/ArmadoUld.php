<?php

namespace App\Support\Air;

use App\Models\Contenedor;
use App\Models\Pieza;
use App\Models\User;
use App\Models\Vuelo;
use App\Support\Log\AlmacenLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageAIR · AIR-05 Armado de ULD.
 *
 * El ULD (pallet o contenedor del avión) es un `contenedor` de tipo ULD atado a un vuelo, con tara y
 * peso máximo. Se leen las piezas: solo entran las de AWB confirmadas en ese vuelo, y nunca por encima
 * del peso máximo (tara + piezas). Cada lectura queda en `lectura` (CONSOLIDACION) y la pieza pasa a
 * CON. "Cerrar ULD" pide el precinto y fija el peso bruto. Lo que no va en un ULD viaja a granel.
 */
class ArmadoUld
{
    public function __construct(private AlmacenLog $almacen) {}

    public function crear(Vuelo $v, array $d, User $user): Contenedor
    {
        if ($v->estado !== 'PROGRAMADO') {
            throw ValidationException::withMessages(['vuelo' => "El vuelo {$v->numero_vuelo} está {$v->estado}: no se arman más ULD."]);
        }
        $codigo = isset($d['codigo']) ? strtoupper(str_replace(' ', '', $d['codigo'])) : null;
        if ($codigo && Contenedor::whereRaw('upper(codigo) = ?', [$codigo])->exists()) {
            throw ValidationException::withMessages(['codigo' => "Ya existe el contenedor {$codigo}."]);
        }
        $codigo ??= 'ULD-'.$v->numero_vuelo.'-'.substr((string) $v->getRawOriginal('fecha'), 5, 2).substr((string) $v->getRawOriginal('fecha'), 8, 2)
            .'-'.(Contenedor::where('vuelo_id', $v->id)->count() + 1);

        return Contenedor::create(['codigo' => $codigo, 'tipo' => 'ULD', 'uld_tipo' => $d['uld_tipo'], 'tara_kg' => $d['tara_kg'], 'peso_max_kg' => $d['peso_max_kg'],
            'sucursal_origen_id' => $v->origen_id, 'sucursal_destino_id' => $v->destino_id, 'vuelo_id' => $v->id, 'created_by' => $user->id]);
    }

    public function json(Contenedor $c): array
    {
        $piezas = Pieza::with('guia')->where('contenedor_id', $c->id)->orderBy('codigo')->get();
        $neto = round((float) $piezas->sum('peso_kg'), 2);
        $bruto = round($neto + (float) $c->tara_kg, 2);
        $max = (float) $c->peso_max_kg;

        return [
            'id' => $c->id, 'codigo' => $c->codigo, 'uld_tipo' => $c->uld_tipo, 'estado' => $c->estado, 'precinto' => $c->precinto, 'vuelo_id' => $c->vuelo_id,
            'tara_kg' => (float) $c->tara_kg, 'peso_max_kg' => $max, 'peso_piezas_kg' => $neto, 'peso_bruto_kg' => $bruto,
            /** Para la barra de peso acumulado. */
            'disponible_kg' => round(max(0, $max - $bruto), 2), 'ocupacion_pct' => $max > 0 ? (int) round(100 * $bruto / $max) : 0,
            'piezas' => $piezas->count(),
            'awb' => $piezas->groupBy('guia_id')->map(fn ($ps) => ['guia_id' => $ps->first()->guia_id, 'awb' => AceptacionAerea::awb($ps->first()->guia),
                'piezas' => $ps->pluck('codigo')->values(), 'peso_kg' => round((float) $ps->sum('peso_kg'), 2)])->values(),
        ];
    }

    /** Leer una pieza (código de la etiqueta). Releerla no la duplica. */
    public function leer(Contenedor $c, string $codigo, User $user): array
    {
        $this->exigirAbierto($c);
        $v = Vuelo::findOrFail($c->vuelo_id);
        $pieza = Pieza::with('guia')->where('codigo', trim($codigo))->first();
        $rechazo = function (string $resultado, string $mensaje, ?Pieza $p = null) use ($c, $codigo, $user) {
            $this->almacen->registrar($user, $c->sucursal_origen_id, 'CONSOLIDACION', $codigo, $resultado, null, $p, null, $mensaje, $c->id);
            throw ValidationException::withMessages(['codigo' => $mensaje]);
        };
        if (! $pieza) {
            $rechazo('DESCONOCIDA', 'Código desconocido.');
        }
        if ($pieza->contenedor_id === $c->id) {
            return ['resultado' => 'DUPLICADA', 'mensaje' => "Ya estaba en {$c->codigo}.", 'uld' => $this->json($c)];
        }
        $confirmada = DB::table('vuelo_reserva')->where('vuelo_id', $v->id)->where('guia_id', $pieza->guia_id)->where('estado', 'CONFIRMADA')->exists();
        if ($pieza->guia->tipo !== 'AWB' || ! $confirmada) {
            $rechazo('AJENA', ($pieza->guia->tipo === 'AWB' ? AceptacionAerea::awb($pieza->guia) : "La guía {$pieza->guia->numero}")
                ." no está confirmada en el vuelo {$v->numero_vuelo}.", $pieza);
        }
        if ($pieza->contenedor_id && ($otro = Contenedor::find($pieza->contenedor_id)) && in_array($otro->estado, ['ABIERTO', 'CERRADO'], true)) {
            throw ValidationException::withMessages(['codigo' => "La pieza ya está en {$otro->codigo}: quitala de ahí primero."]);
        }
        $actual = $this->json($c);
        if ((float) $pieza->peso_kg > $actual['disponible_kg']) {
            throw ValidationException::withMessages(['codigo' => "Supera el peso máximo de {$c->codigo}: quedan {$actual['disponible_kg']} kg y la pieza pesa ".(float) $pieza->peso_kg.' kg.']);
        }
        DB::transaction(function () use ($c, $pieza, $user, $codigo) {
            DB::table('contenedor_pieza')->upsert([['contenedor_id' => $c->id, 'pieza_id' => $pieza->id, 'agregada_en' => now()->format('Y-m-d H:i:s'), 'retirada_en' => null]],
                ['contenedor_id', 'pieza_id'], ['agregada_en', 'retirada_en']);
            $pieza->update(['contenedor_id' => $c->id, 'ubicacion_id' => null]);
            $this->almacen->registrar($user, $c->sucursal_origen_id, 'CONSOLIDACION', $codigo, 'OK', null, $pieza, null, null, $c->id);
            $this->almacen->evento($pieza, 'CON', $c->sucursal_origen_id, $user, "Armada en el ULD {$c->codigo}");
        });

        return ['resultado' => 'OK', 'mensaje' => "Agregada a {$c->codigo}.", 'uld' => $this->json($c)];
    }

    public function quitar(Contenedor $c, Pieza $pieza, User $user): array
    {
        $this->exigirAbierto($c);
        if ($pieza->contenedor_id !== $c->id) {
            throw ValidationException::withMessages(['pieza' => "La pieza no está en {$c->codigo}."]);
        }
        DB::transaction(function () use ($c, $pieza, $user) {
            DB::table('contenedor_pieza')->where('contenedor_id', $c->id)->where('pieza_id', $pieza->id)->update(['retirada_en' => now()->format('Y-m-d H:i:s')]);
            $pieza->update(['contenedor_id' => null]);
            $this->almacen->registrar($user, $c->sucursal_origen_id, 'DESCONSOLIDACION', $pieza->codigo, 'OK', null, $pieza, null, "Quitada de {$c->codigo}", $c->id);
        });

        return $this->json($c);
    }

    public function cerrar(Contenedor $c, string $precinto): array
    {
        $this->exigirAbierto($c);
        $j = $this->json($c);
        if ($j['piezas'] === 0) {
            throw ValidationException::withMessages(['uld' => "El ULD {$c->codigo} está vacío."]);
        }
        $c->update(['estado' => 'CERRADO', 'precinto' => $precinto, 'peso_kg' => $j['peso_bruto_kg'], 'cerrado_en' => now()->format('Y-m-d H:i:s')]);

        return $this->json($c->refresh());
    }

    private function exigirAbierto(Contenedor $c): void
    {
        if ($c->estado !== 'ABIERTO') {
            throw ValidationException::withMessages(['uld' => "El ULD {$c->codigo} está ".mb_strtolower($c->estado).'.']);
        }
        if (Vuelo::whereKey($c->vuelo_id)->value('estado') !== 'PROGRAMADO') {
            throw ValidationException::withMessages(['uld' => 'El vuelo ya cerró: no se cambia la carga.']);
        }
    }
}
