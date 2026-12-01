<?php

namespace App\Support\Box;

use App\Models\BoxTarifa;
use App\Models\Branch;
use App\Models\Casillero;
use App\Models\Ciudad;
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
 * El casillero es del cliente (uno por cliente): código `{prefijo}{número}` (BOX1234, correlativo
 * desde `box.numero_inicial_casillero`), el warehouse donde recibe, la sucursal de Bolivia donde
 * retira y su tarifa (la predeterminada si no se elige). La "dirección de compra"
 * es la del warehouse de Miami con el nombre del cliente y su código: así lo identifica el
 * operador cuando llega el paquete. La prealerta es el aviso del cliente de una compra en camino
 * (tienda, tracking, contenido, valor y factura): cuando el paquete llega, el operador la encuentra
 * escaneando el tracking.
 */
class Casilleros
{
    /** Códigos del catálogo de categorías de contenido (normal, electrónico, frágil…). */
    public static function categorias(): array
    {
        return DB::table('categoria_contenido')->where('aceptada_por_defecto', true)->orderBy('orden')->pluck('codigo')->all();
    }

    public function abrir(Cliente $cliente, int $sucursalDestinoId, ?int $warehouseId = null, ?int $tarifaId = null): Casillero
    {
        if ($c = Casillero::where('cliente_id', $cliente->id)->first()) {
            throw ValidationException::withMessages(['cliente_id' => "{$cliente->nombre} ya tiene el casillero {$c->codigo}."]);
        }
        $destino = Branch::findOrFail($sucursalDestinoId);
        if ($destino->tipo === 'WAREHOUSE') {
            throw ValidationException::withMessages(['sucursal_destino_id' => 'La sucursal de destino es una sucursal en Bolivia.']);
        }
        $warehouseId ??= Branch::where('tipo', 'WAREHOUSE')->where('activa', true)->orderBy('id')->value('id')
            ?? throw ValidationException::withMessages(['warehouse_id' => 'La empresa todavía no tiene un warehouse (sucursal de tipo WAREHOUSE).']);
        $tarifaId ??= CotizadorBox::tarifaPorDefecto()?->id;

        return DB::transaction(function () use ($cliente, $destino, $warehouseId, $tarifaId) {
            DB::statement('LOCK TABLE casillero IN SHARE ROW EXCLUSIVE MODE');
            $numero = max((int) Casillero::max('numero') + 1, (int) ParametrosEmpresa::valor('box', 'numero_inicial_casillero'));

            return Casillero::create(['numero' => $numero, 'codigo' => ParametrosEmpresa::valor('box', 'prefijo_casillero').$numero, 'cliente_id' => $cliente->id,
                'warehouse_id' => $warehouseId, 'sucursal_destino_id' => $destino->id, 'tarifa_id' => $tarifaId, 'estado' => 'ACTIVO']);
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
        $c->loadMissing(['cliente:id,nombre,celular,nro_documento,nit', 'warehouse:id,name', 'sucursalDestino:id,name,ciudad_id', 'tarifa']);
        $desdeMes = now()->setTimezone('America/La_Paz')->startOfMonth()->utc()->format('Y-m-d H:i:s');

        return [
            'id' => $c->id, 'codigo' => $c->codigo, 'estado' => $c->estado,
            'cliente' => ['id' => $c->cliente_id, 'nombre' => $c->cliente?->nombre, 'celular' => $c->cliente?->celular,
                'documento' => $c->cliente?->nro_documento ?? $c->cliente?->nit],
            'warehouse' => ['id' => $c->warehouse_id, 'nombre' => $c->warehouse?->name],
            'sucursal_destino' => ['id' => $c->sucursal_destino_id, 'nombre' => $c->sucursalDestino?->name,
                'ciudad' => $c->sucursalDestino ? Ciudad::whereKey($c->sucursalDestino->ciudad_id)->value('nombre') : null],
            'tarifa' => $c->tarifa ? self::tarifaJson($c->tarifa) : null,
            'paquetes_mes' => Guia::where('tipo', 'BOX')->where('cliente_id', $c->cliente_id)->where('created_at', '>=', $desdeMes)->count(),
            'prealertas_pendientes' => Prealerta::where('casillero_id', $c->id)->where('estado', 'PENDIENTE')->count(),
            ...($detalle ? ['direccion_de_compra' => self::direccionDeCompra($c)] : []),
        ];
    }

    public static function tarifaJson(BoxTarifa $t): array
    {
        return ['id' => $t->id, 'nombre' => $t->nombre, 'modalidad' => $t->modalidad, 'usd_kg' => (float) $t->usd_kg, 'cobrable' => $t->cobrable,
            'factor_volumetrico' => (float) $t->factor_volumetrico, 'redondeo_kg' => (float) $t->redondeo_kg, 'minimo_kg' => (float) $t->minimo_kg,
            'predeterminada' => $t->predeterminada, 'activa' => $t->activa, 'vigente_desde' => $t->vigente_desde?->toDateString()];
    }

    // ── Prealertas ──────────────────────────────────────────────────────────────────────────────

    public function prealertar(Casillero $c, array $d, ?UploadedFile $factura): Prealerta
    {
        if ($c->estado !== 'ACTIVO') {
            throw ValidationException::withMessages(['casillero' => 'Tu casillero está suspendido: contactá a la empresa.']);
        }
        $this->exigirTrackingLibre($d['tracking']);
        $p = Prealerta::create(collect($d)->only(['tienda', 'transportista_ext', 'tracking', 'contenido', 'valor_usd', 'categoria'])->all() + ['casillero_id' => $c->id]);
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
        $p->update(collect($d)->only(['tienda', 'transportista_ext', 'tracking', 'contenido', 'valor_usd', 'categoria'])->all());
        if ($factura) {
            $p->update(['factura_url' => $factura->store("box/facturas/{$p->id}", 'local')]);
        }

        return $p->refresh();
    }

    public function anular(Prealerta $p): void
    {
        $this->exigirPendiente($p);
        $p->update(['estado' => 'CANCELADA']);
    }

    public static function prealertaJson(Prealerta $p): array
    {
        return [
            'id' => $p->id, 'tienda' => $p->tienda, 'transportista_ext' => $p->transportista_ext, 'tracking' => $p->tracking, 'contenido' => $p->contenido, 'valor_usd' => (float) $p->valor_usd,
            'categoria' => $p->categoria, 'tiene_factura' => (bool) $p->factura_url, 'estado' => $p->estado, 'guia_id' => $p->guia_id,
            'creada_en' => str_replace(' ', 'T', substr((string) $p->getRawOriginal('created_at'), 0, 19)).'Z',
        ];
    }

    private function exigirTrackingLibre(string $tracking): void
    {
        if (Prealerta::whereRaw('upper(tracking) = upper(?)', [trim($tracking)])->where('estado', '<>', 'CANCELADA')->exists()) {
            throw ValidationException::withMessages(['tracking' => 'Ya hay una prealerta con ese tracking.']);
        }
    }

    private function exigirPendiente(Prealerta $p): void
    {
        if ($p->estado !== 'PENDIENTE') {
            throw ValidationException::withMessages(['prealerta' => 'El paquete ya llegó al warehouse (o la prealerta se canceló): no se cambia.']);
        }
    }
}
