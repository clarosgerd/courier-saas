<?php

namespace App\Support\Box;

use App\Models\BoxTarifa;
use App\Models\Casillero;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Prealerta;
use App\Support\ParametrosEmpresa;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageBOX · casilleros y prealertas.
 *
 * El casillero es del cliente (uno por cliente): código correlativo `{prefijo}{0001}`, ciudad de
 * entrega en Bolivia y tarifa (la aérea activa más barata si no se elige). La "dirección de compra"
 * es la del warehouse de Miami con el nombre del cliente y su código: así lo identifica el
 * operador cuando llega el paquete. La prealerta es el aviso del cliente de una compra en camino
 * (tienda, tracking, contenido, valor y factura): cuando el paquete llega, el operador la encuentra
 * escaneando el tracking.
 */
class Casilleros
{
    public const CATEGORIAS = ['GENERAL' => 'General', 'ELECTRONICOS' => 'Electrónicos', 'ROPA' => 'Ropa y calzado', 'COSMETICOS' => 'Cosméticos',
        'LIBROS' => 'Libros', 'REPUESTOS' => 'Repuestos', 'SUPLEMENTOS' => 'Suplementos y vitaminas'];

    public function abrir(Cliente $cliente, int $ciudadId, ?int $tarifaId = null): Casillero
    {
        if ($c = Casillero::where('cliente_id', $cliente->id)->first()) {
            throw ValidationException::withMessages(['cliente_id' => "{$cliente->nombre} ya tiene el casillero {$c->codigo}."]);
        }
        $tarifaId ??= BoxTarifa::where('activa', true)->where('modalidad', 'AEREO')->orderBy('usd_kg')->value('id');

        return DB::transaction(function () use ($cliente, $ciudadId, $tarifaId) {
            DB::statement('LOCK TABLE casillero IN SHARE ROW EXCLUSIVE MODE');
            $prefijo = (string) ParametrosEmpresa::valor('box', 'prefijo_casillero');
            $ultimo = (int) Casillero::where('codigo', 'like', $prefijo.'%')->selectRaw(sprintf('max(cast(substring(codigo from %d) as integer)) as n', strlen($prefijo) + 1))->value('n');

            return Casillero::create(['codigo' => $prefijo.str_pad((string) ($ultimo + 1), 4, '0', STR_PAD_LEFT), 'cliente_id' => $cliente->id,
                'ciudad_id' => $ciudadId, 'tarifa_id' => $tarifaId, 'estado' => 'ACTIVO']);
        });
    }

    /** La dirección que el cliente pone en la tienda al comprar. */
    public static function direccionDeCompra(Casillero $c): array
    {
        $nombre = $c->cliente?->nombre;

        return [
            'nombre' => trim("{$nombre} {$c->codigo}"), 'direccion' => (string) ParametrosEmpresa::valor('box', 'direccion_warehouse'),
            'telefono' => ParametrosEmpresa::valor('box', 'telefono_warehouse'),
            'indicacion' => "Poné tu código {$c->codigo} junto a tu nombre en cada compra.",
        ];
    }

    public static function json(Casillero $c, bool $detalle = false): array
    {
        $c->loadMissing(['cliente:id,nombre,celular,nro_documento,nit', 'ciudad:id,nombre', 'tarifa']);
        $desdeMes = now()->setTimezone('America/La_Paz')->startOfMonth()->utc()->format('Y-m-d H:i:s');

        return [
            'id' => $c->id, 'codigo' => $c->codigo, 'estado' => $c->estado,
            'cliente' => ['id' => $c->cliente_id, 'nombre' => $c->cliente?->nombre, 'celular' => $c->cliente?->celular,
                'documento' => $c->cliente?->nro_documento ?? $c->cliente?->nit],
            'ciudad' => ['id' => $c->ciudad_id, 'nombre' => $c->ciudad?->nombre],
            'tarifa' => $c->tarifa ? self::tarifaJson($c->tarifa) : null,
            'paquetes_mes' => Guia::where('tipo', 'BOX')->where('cliente_id', $c->cliente_id)->where('created_at', '>=', $desdeMes)->count(),
            'prealertas_pendientes' => Prealerta::where('casillero_id', $c->id)->where('estado', 'PENDIENTE')->count(),
            ...($detalle ? ['direccion_de_compra' => self::direccionDeCompra($c)] : []),
        ];
    }

    public static function tarifaJson(BoxTarifa $t): array
    {
        return ['id' => $t->id, 'nombre' => $t->nombre, 'modalidad' => $t->modalidad, 'usd_kg' => (float) $t->usd_kg, 'cobrable' => $t->cobrable,
            'redondeo_kg' => (float) $t->redondeo_kg, 'minimo_usd' => (float) $t->minimo_usd, 'activa' => $t->activa];
    }

    // ── Prealertas ──────────────────────────────────────────────────────────────────────────────

    public function prealertar(Casillero $c, array $d, ?UploadedFile $factura): Prealerta
    {
        if ($c->estado !== 'ACTIVO') {
            throw ValidationException::withMessages(['casillero' => 'Tu casillero está suspendido: contactá a la empresa.']);
        }
        $this->exigirTrackingLibre($d['tracking']);
        $p = Prealerta::create(collect($d)->only(['tienda', 'tracking', 'contenido', 'valor_usd', 'categoria'])->all() + ['casillero_id' => $c->id]);
        if ($factura) {
            $p->update(['factura_url' => $factura->store("box/facturas/{$p->id}", 'local')]);
        }

        return $p;
    }

    public function editar(Prealerta $p, array $d, ?UploadedFile $factura): Prealerta
    {
        $this->exigirPendiente($p);
        if (isset($d['tracking']) && $d['tracking'] !== $p->tracking) {
            $this->exigirTrackingLibre($d['tracking']);
        }
        $p->update(collect($d)->only(['tienda', 'tracking', 'contenido', 'valor_usd', 'categoria'])->all());
        if ($factura) {
            $p->update(['factura_url' => $factura->store("box/facturas/{$p->id}", 'local')]);
        }

        return $p->refresh();
    }

    public function anular(Prealerta $p): void
    {
        $this->exigirPendiente($p);
        $p->update(['estado' => 'ANULADA']);
    }

    public static function prealertaJson(Prealerta $p): array
    {
        return [
            'id' => $p->id, 'tienda' => $p->tienda, 'tracking' => $p->tracking, 'contenido' => $p->contenido, 'valor_usd' => (float) $p->valor_usd,
            'categoria' => $p->categoria, 'tiene_factura' => (bool) $p->factura_url, 'estado' => $p->estado, 'guia_id' => $p->guia_id,
            'creada_en' => str_replace(' ', 'T', substr((string) $p->getRawOriginal('created_at'), 0, 19)).'Z',
        ];
    }

    private function exigirTrackingLibre(string $tracking): void
    {
        if (Prealerta::whereRaw('upper(tracking) = upper(?)', [trim($tracking)])->where('estado', '<>', 'ANULADA')->exists()) {
            throw ValidationException::withMessages(['tracking' => 'Ya hay una prealerta con ese tracking.']);
        }
    }

    private function exigirPendiente(Prealerta $p): void
    {
        if ($p->estado !== 'PENDIENTE') {
            throw ValidationException::withMessages(['prealerta' => 'El paquete ya llegó al warehouse (o la prealerta se anuló): no se cambia.']);
        }
    }
}
