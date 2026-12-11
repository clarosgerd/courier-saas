<?php

namespace App\Support\Pagos;

use App\Actions\Facturacion\FacturarCobroAction;
use App\Jobs\EnviarFacturaErp;
use App\Models\Cliente;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-24 Cupones como forma de pago (y su uso en el mostrador y en StageCLI).
 *
 * - SALDO: un monto en Bs que se consume en uno o varios envíos.
 * - ENVIO: cubre N envíos completos (opcionalmente de un servicio y hasta X kg).
 * - DESCUENTO: rebaja un monto fijo o un porcentaje de un envío.
 *
 * Un cupón paga el flete de una guía (un cupón por guía): queda un `pago` FLETE medio CUPON y un
 * `cupon_uso`; lo que no cubre se cobra con otro medio. Modo de facturación: VENTA (ya se facturó al
 * venderlo: el envío no genera otra factura por esa parte), USO (se factura al usarlo) o DESCUENTO
 * (rebaja lo que se factura del envío). Por eso solo el pago de un cupón de USO es `facturable`.
 */
class Cupones
{
    public const TIPOS = ['SALDO' => 'Saldo', 'ENVIO' => 'Envíos', 'DESCUENTO' => 'Descuento'];

    /** Modo de facturación sugerido según el tipo. */
    public const MODO_SUGERIDO = ['SALDO' => 'VENTA', 'ENVIO' => 'VENTA', 'DESCUENTO' => 'DESCUENTO'];

    public function __construct(private FacturarCobroAction $facturacion = new FacturarCobroAction) {}

    // ---- Emisión ---------------------------------------------------------------------------

    public function crear(array $d, User $u): object
    {
        $codigo = isset($d['codigo']) ? strtoupper(trim($d['codigo'])) : $this->codigoNuevo();
        $this->exigirLibres([$codigo]);

        return DB::table('cupon')->find(DB::table('cupon')->insertGetId($this->fila($d, $codigo, null, $u)));
    }

    /** Emitir un lote: PREFIJO + correlativo de 4 dígitos (NAV26-0001 … NAV26-0050). */
    public function emitirLote(array $d, int $cantidad, string $prefijo, User $u): Collection
    {
        $prefijo = strtoupper(trim($prefijo));
        $ancho = max(4, strlen((string) $cantidad));
        $codigos = collect(range(1, $cantidad))->map(fn ($i) => $prefijo.str_pad((string) $i, $ancho, '0', STR_PAD_LEFT));
        if (strlen($codigos->last()) > 20) {
            throw ValidationException::withMessages(['prefijo' => 'El prefijo es muy largo: los códigos no pueden pasar de 20 caracteres.']);
        }
        $this->exigirLibres($codigos->all());
        $lote = rtrim($prefijo, '-');

        DB::transaction(fn () => $codigos->chunk(200)->each(fn ($parte) => DB::table('cupon')->insert($parte->map(fn ($c) => $this->fila($d, $c, $lote, $u))->values()->all())));

        return DB::table('cupon')->whereIn('codigo', $codigos)->orderBy('codigo')->get();
    }

    public function anular(int $id, string $motivo): object
    {
        $c = $this->obtener($id);
        if ($c->estado === 'ANULADO') {
            throw ValidationException::withMessages(['cupon' => 'El cupón ya está anulado.']);
        }
        DB::table('cupon')->where('id', $id)->update(['estado' => 'ANULADO', 'motivo_anulacion' => $motivo, 'anulado_en' => now()->format('Y-m-d H:i:s')]);

        return $this->obtener($id);
    }

    /** Anular un uso: el pago queda anulado y el saldo (o el envío) vuelve al cupón. */
    public function anularUso(int $usoId, string $motivo): object
    {
        return DB::transaction(function () use ($usoId, $motivo) {
            $uso = DB::table('cupon_uso')->lockForUpdate()->find($usoId) ?? abort(404);
            if ($uso->anulado_en) {
                throw ValidationException::withMessages(['uso' => 'Ese uso ya está anulado.']);
            }
            $guia = DB::table('guia')->where('id', $uso->guia_id)->first(['estado']);
            if ($guia && in_array($guia->estado, ['ENT'], true)) {
                throw ValidationException::withMessages(['uso' => 'El envío ya se entregó: el uso no se puede anular.']);
            }
            DB::table('cupon_uso')->where('id', $usoId)->update(['anulado_en' => now()->format('Y-m-d H:i:s'), 'motivo_anulacion' => $motivo]);
            if ($uso->pago_id) {
                Pago::whereKey($uso->pago_id)->update(['estado' => 'ANULADO']);
            }
            DB::table('cupon')->where('id', $uso->cupon_id)->where('estado', 'AGOTADO')->update(['estado' => 'ACTIVO']);

            return $this->obtener($uso->cupon_id);
        });
    }

    /**
     * Venta en mostrador de un cupón prepagado (modo VENTA con precio de venta): el cobro (efectivo
     * con su cambio o QR) entra a la caja del que vende (concepto VENTA_CUPON) y la venta se factura.
     *
     * @return array{cupon: object, pago: Pago, cambio: ?float}
     */
    public function vender(string $codigo, array $cobro, ?array $factura, User $u, int $sucursalId): array
    {
        $c = DB::table('cupon')->where('codigo', strtoupper(trim($codigo)))->first()
            ?? throw ValidationException::withMessages(['codigo' => "El cupón {$codigo} no existe."]);
        if ($c->modo_facturacion !== 'VENTA' || ! $c->precio_venta) {
            throw ValidationException::withMessages(['codigo' => 'Solo se vende un cupón de modo "Vendido" con precio de venta.']);
        }
        if (self::estado($c) !== 'ACTIVO') {
            throw ValidationException::withMessages(['codigo' => "El cupón {$c->codigo} no está activo."]);
        }
        if (Pago::where('cupon_id', $c->id)->where('concepto', 'VENTA_CUPON')->where('estado', 'CONFIRMADO')->exists()) {
            throw ValidationException::withMessages(['codigo' => "El cupón {$c->codigo} ya se vendió."]);
        }
        $precio = round((float) $c->precio_venta, 2);
        if ($cobro['medio'] === 'EFECTIVO' && (float) ($cobro['recibido'] ?? 0) + 0.001 < $precio) {
            throw ValidationException::withMessages(['cobro.recibido' => 'Lo recibido no alcanza: son Bs '.number_format($precio, 2, ',', '.').'.']);
        }
        $pago = DB::transaction(function () use ($c, $cobro, $factura, $u, $sucursalId, $precio) {
            $pago = Pago::create(['cliente_id' => $c->cliente_id, 'concepto' => 'VENTA_CUPON', 'medio' => $cobro['medio'], 'importe' => $precio,
                'estado' => 'CONFIRMADO', 'cupon_id' => $c->id, 'referencia_externa' => $cobro['referencia'] ?? null,
                'cobrado_por' => $u->id, 'sucursal_id' => $sucursalId, 'pagado_en' => now()]);
            if (! $c->factura_id) {
                $this->facturarVenta($c->id, $factura, $u, $cobro['medio'], $sucursalId);
            }

            return $pago;
        });

        return ['cupon' => $this->obtener($c->id), 'pago' => $pago,
            'cambio' => $cobro['medio'] === 'EFECTIVO' ? round((float) $cobro['recibido'] - $precio, 2) : null];
    }

    /** Factura de la venta de un cupón prepagado (modo VENTA con precio de venta). */
    public function facturarVenta(int $id, ?array $datos, User $u, ?string $medio = null, ?int $sucursalId = null): object
    {
        $c = $this->obtener($id);
        if ($c->modo_facturacion !== 'VENTA' || ! $c->precio_venta) {
            throw ValidationException::withMessages(['cupon' => 'Solo se factura la venta de un cupón de modo "Vendido" con precio de venta.']);
        }
        if ($c->factura_id) {
            throw ValidationException::withMessages(['cupon' => 'La venta de este cupón ya está facturada.']);
        }
        $cliente = $c->cliente_id ? Cliente::find($c->cliente_id) : null;
        DB::transaction(function () use ($c, $datos, $u, $cliente, $medio, $sucursalId) {
            $factura = Factura::create([
                'cliente_id' => $cliente?->id, 'tipo' => 'INDIVIDUAL', 'importe_total' => $c->precio_venta, 'estado' => 'PENDIENTE', 'created_by' => $u->id,
                'sucursal_id' => $sucursalId, 'medio_pago' => $medio,
                'nit_ci' => ($datos['nit_ci'] ?? null) ?: ($c->nit ?: ($cliente ? ($cliente->nit ?: $cliente->nro_documento) : null)) ?: '0',
                'razon_social' => ($datos['razon_social'] ?? null) ?: ($cliente ? ($cliente->razon_social ?: $cliente->nombre) : null) ?: 'S/N',
            ]);
            $factura->agregarLinea('VENTA_CUPON', (float) $c->precio_venta, referencia: $c->codigo);
            DB::table('cupon')->where('id', $c->id)->update(['factura_id' => $factura->id]);
            EnviarFacturaErp::dispatch($factura->id)->afterCommit();
        });

        return $this->obtener($id);
    }

    // ---- Uso -------------------------------------------------------------------------------

    /**
     * Lo que cubriría un cupón sobre un importe, sin usarlo (CLI-08 "muestra lo que cubre y el saldo
     * que le queda"; el mostrador lo usa para saber cuánto cobrar con otro medio).
     *
     * @return array{codigo: string, tipo: string, cubre: float, resto: float, saldo_despues: ?float, envios_restantes_despues: ?int}
     */
    public function previsualizar(string $codigo, float $importe, ?int $clienteId, ?int $servicioId, ?float $pesoKg): array
    {
        $c = DB::table('cupon')->where('codigo', strtoupper(trim($codigo)))->first();
        $cubre = $this->calcular($c, $importe, $clienteId, $servicioId, $pesoKg, strtoupper(trim($codigo)));
        $s = $this->saldo($c);

        return ['codigo' => $c->codigo, 'tipo' => $c->tipo, 'cubre' => $cubre, 'resto' => round($importe - $cubre, 2),
            'saldo_despues' => $c->tipo === 'SALDO' ? round($s['saldo'] - $cubre, 2) : null,
            'envios_restantes_despues' => $c->tipo === 'ENVIO' ? $s['envios_restantes'] - 1 : null];
    }

    /**
     * Usa un cupón para el flete pendiente de una guía (total menos lo ya pagado del flete).
     * Si el cupón es de USO, factura la parte que cubre. Devuelve el pago (medio CUPON).
     */
    public function aplicar(string $codigo, Guia $g, ?User $u, ?int $sucursalId = null, ?array $facturaDatos = null): Pago
    {
        return DB::transaction(function () use ($codigo, $g, $u, $sucursalId, $facturaDatos) {
            $codigo = strtoupper(trim($codigo));
            $c = DB::table('cupon')->where('codigo', $codigo)->lockForUpdate()->first();
            $pagado = (float) Pago::where('guia_id', $g->id)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')->sum('importe');
            $base = round((float) $g->importe_total - $pagado, 2);
            $monto = $this->calcular($c, $base, $g->cliente_id, $g->servicio_id, $g->peso_tarifable_kg !== null ? (float) $g->peso_tarifable_kg : null, $codigo);
            if (DB::table('cupon_uso')->where('guia_id', $g->id)->whereNull('anulado_en')->exists()) {
                throw ValidationException::withMessages(['cupon' => 'Este envío ya se pagó con un cupón: se usa uno por envío.']);
            }

            $pago = Pago::create([
                'cliente_id' => $g->cliente_id, 'guia_id' => $g->id, 'concepto' => 'FLETE', 'medio' => 'CUPON', 'importe' => $monto,
                'estado' => 'CONFIRMADO', 'cupon_id' => $c->id, 'facturable' => $c->modo_facturacion === 'USO',
                'cobrado_por' => $u?->id, 'sucursal_id' => $sucursalId ?? $g->sucursal_origen_id, 'pagado_en' => now(),
            ]);
            DB::table('cupon_uso')->insert(['cupon_id' => $c->id, 'guia_id' => $g->id, 'cliente_id' => $g->cliente_id, 'monto_aplicado' => $monto,
                'envios_usados' => $c->tipo === 'ENVIO' ? 1 : 0, 'pago_id' => $pago->id, 'usado_por' => $u?->id, 'usado_en' => now()->format('Y-m-d H:i:s')]);
            $s = $this->saldo($c);
            if (($c->tipo === 'SALDO' && $s['saldo'] <= 0) || ($c->tipo === 'ENVIO' && $s['envios_restantes'] <= 0)) {
                DB::table('cupon')->where('id', $c->id)->update(['estado' => 'AGOTADO']);
            }

            // De USO: la parte que cubre se factura ahora, a quien paga el envío.
            if ($c->modo_facturacion === 'USO') {
                $cliente = $g->cliente;
                $this->facturacion->facturar($g, $monto, $facturaDatos, $cliente ? [
                    'cliente_id' => $cliente->id,
                    'nit_ci' => $cliente->tipo_persona === 'CORPORATIVO' ? $cliente->nit : ($cliente->nit ?: $cliente->nro_documento),
                    'razon_social' => $cliente->razon_social ?: $cliente->nombre,
                ] : [], $u, $sucursalId ?? $g->sucursal_origen_id, 'CUPON');
            }

            return $pago;
        });
    }

    /** Monto que cubre un cupón sobre un importe, o un 422 en `cupon` con el motivo. */
    private function calcular(?object $c, float $importe, ?int $clienteId, ?int $servicioId, ?float $pesoKg, string $codigo): float
    {
        $no = fn (string $m) => throw ValidationException::withMessages(['cupon' => $m]);
        $c ?: $no("El cupón {$codigo} no existe.");
        $estado = self::estado($c);
        if ($estado !== 'ACTIVO') {
            $no("El cupón {$c->codigo} está ".mb_strtolower(['AGOTADO' => 'agotado', 'VENCIDO' => 'vencido', 'ANULADO' => 'anulado'][$estado]).'.');
        }
        if (today()->toDateString() < substr((string) $c->vigente_desde, 0, 10)) {
            $no("El cupón {$c->codigo} rige desde el ".date('d/m/Y', strtotime((string) $c->vigente_desde)).'.');
        }
        if ($c->cliente_id && (int) $c->cliente_id !== (int) $clienteId) {
            $no("El cupón {$c->codigo} es de otro cliente.");
        }
        if ($c->nit && ! DB::table('cliente')->where('id', $clienteId)->where(fn ($q) => $q->where('nit', $c->nit)->orWhere('nro_documento', $c->nit))->exists()) {
            $no("El cupón {$c->codigo} es de otro cliente.");
        }
        if ($c->servicio_id && (int) $c->servicio_id !== (int) $servicioId) {
            $no("El cupón {$c->codigo} es solo para el servicio ".DB::table('servicio')->where('id', $c->servicio_id)->value('nombre').'.');
        }
        if ($c->peso_max_kg !== null && (float) ($pesoKg ?? 0) > (float) $c->peso_max_kg) {
            $no("El cupón {$c->codigo} cubre envíos de hasta ".rtrim(rtrim(number_format((float) $c->peso_max_kg, 2, ',', ''), '0'), ',').' kg.');
        }
        if ($importe <= 0) {
            $no('Este envío no tiene nada por pagar.');
        }
        if ($importe < (float) $c->monto_minimo) {
            $no('El envío no alcanza el monto mínimo del cupón (Bs '.number_format((float) $c->monto_minimo, 2, ',', '.').').');
        }
        if ($c->usos_max_por_cliente && DB::table('cupon_uso')->where('cupon_id', $c->id)->where('cliente_id', $clienteId)->whereNull('anulado_en')->count() >= $c->usos_max_por_cliente) {
            $no("Ya usaste el cupón {$c->codigo} el máximo de veces permitido.");
        }
        $s = $this->saldo($c);
        $monto = match ($c->tipo) {
            'SALDO' => min($s['saldo'], $importe),
            'ENVIO' => $s['envios_restantes'] > 0 ? $importe : $no("El cupón {$c->codigo} ya no tiene envíos disponibles."),
            default => min($c->valor !== null ? (float) $c->valor : round($importe * (float) $c->porcentaje / 100, 2), $importe),
        };
        if ($monto <= 0) {
            $no("El cupón {$c->codigo} no tiene saldo.");
        }

        return round($monto, 2);
    }

    // ---- Consulta --------------------------------------------------------------------------

    /** @return array{usos: int, monto_usado: float, saldo: ?float, envios_restantes: ?int} */
    public function saldo(object $c): array
    {
        $u = DB::table('cupon_uso')->where('cupon_id', $c->id)->whereNull('anulado_en')
            ->selectRaw('count(*) as n, coalesce(sum(monto_aplicado), 0) as monto, coalesce(sum(envios_usados), 0) as envios')->first();

        return ['usos' => (int) $u->n, 'monto_usado' => round((float) $u->monto, 2),
            'saldo' => $c->tipo === 'SALDO' ? round((float) $c->valor - (float) $u->monto, 2) : null,
            'envios_restantes' => $c->tipo === 'ENVIO' ? (int) $c->envios_incluidos - (int) $u->envios : null];
    }

    /** El estado al día: un ACTIVO con la vigencia pasada se muestra VENCIDO. */
    public static function estado(object $c): string
    {
        return $c->estado === 'ACTIVO' && $c->vigente_hasta && substr((string) $c->vigente_hasta, 0, 10) < today()->toDateString() ? 'VENCIDO' : $c->estado;
    }

    /** Activos, monto emitido (saldo en Bs), monto usado y saldo pendiente. */
    public function indicadores(): array
    {
        $hoy = today()->toDateString();
        $vigentes = fn ($q) => $q->where('cupon.estado', 'ACTIVO')->where(fn ($w) => $w->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $hoy));
        $usado = fn () => DB::table('cupon_uso')->whereNull('cupon_uso.anulado_en');
        $emitido = (float) DB::table('cupon')->where('tipo', 'SALDO')->where('estado', '<>', 'ANULADO')->sum('valor');
        $usadoSaldo = (float) $usado()->join('cupon', 'cupon.id', '=', 'cupon_uso.cupon_id')->where('cupon.tipo', 'SALDO')->where('cupon.estado', '<>', 'ANULADO')->sum('monto_aplicado');
        $pendiente = (float) DB::table('cupon')->where('tipo', 'SALDO')->where($vigentes)->sum('valor')
            - (float) $usado()->join('cupon', 'cupon.id', '=', 'cupon_uso.cupon_id')->where('cupon.tipo', 'SALDO')->where($vigentes)->sum('monto_aplicado');

        return ['activos' => DB::table('cupon')->where($vigentes)->count(), 'monto_emitido' => round($emitido, 2),
            'monto_usado' => round((float) $usado()->sum('monto_aplicado'), 2), 'monto_usado_saldo' => round($usadoSaldo, 2), 'saldo_pendiente' => round($pendiente, 2)];
    }

    /** CLI-15 "Mis cupones": los asignados al cliente (o a su NIT) y los que ya usó. */
    public function deCliente(Cliente $cliente): Collection
    {
        $docs = array_values(array_filter([$cliente->nit, $cliente->nro_documento]));

        return DB::table('cupon')->where('estado', '<>', 'ANULADO')
            ->where(fn ($q) => $q->where('cliente_id', $cliente->id)->when($docs, fn ($w) => $w->orWhereIn('nit', $docs))
                ->orWhereIn('id', DB::table('cupon_uso')->where('cliente_id', $cliente->id)->select('cupon_id')))
            ->orderByDesc('id')->get();
    }

    public function obtener(int $id): object
    {
        return DB::table('cupon')->find($id) ?? abort(404);
    }

    public function json(object $c, bool $detalle = false, ?int $soloCliente = null): array
    {
        $s = $this->saldo($c);
        $bs = fn ($v) => 'Bs '.number_format((float) $v, 2, ',', '.');

        return [
            'id' => $c->id, 'codigo' => $c->codigo, 'lote' => $c->lote, 'tipo' => $c->tipo,
            'valor' => $c->valor !== null ? (float) $c->valor : null, 'porcentaje' => $c->porcentaje !== null ? (float) $c->porcentaje : null,
            'envios_incluidos' => $c->envios_incluidos !== null ? (int) $c->envios_incluidos : null,
            /** "Bs 100,00", "10 envíos" o "10 %". */
            'valor_texto' => match ($c->tipo) {
                'SALDO' => $bs($c->valor), 'ENVIO' => $c->envios_incluidos.' envío'.((int) $c->envios_incluidos === 1 ? '' : 's'),
                default => $c->porcentaje !== null ? rtrim(rtrim(number_format((float) $c->porcentaje, 2, ',', ''), '0'), ',').' %' : $bs($c->valor),
            },
            /** null = "Cualquiera". */
            'cliente' => $c->cliente_id ? DB::table('cliente')->where('id', $c->cliente_id)->first(['id', 'nombre']) : null,
            'nit' => $c->nit,
            'vigente_desde' => substr((string) $c->vigente_desde, 0, 10), 'vigente_hasta' => $c->vigente_hasta ? substr((string) $c->vigente_hasta, 0, 10) : null,
            ...$s,
            /** Lo consumido (0 a 1), para la barra. */
            'avance' => match ($c->tipo) {
                'SALDO' => round($s['monto_usado'] / max(0.01, (float) $c->valor), 3),
                'ENVIO' => round(((int) $c->envios_incluidos - $s['envios_restantes']) / max(1, (int) $c->envios_incluidos), 3),
                default => null,
            },
            'estado' => self::estado($c), 'modo_facturacion' => $c->modo_facturacion,
            'restricciones' => ['servicio' => $c->servicio_id ? DB::table('servicio')->where('id', $c->servicio_id)->value('nombre') : null,
                'peso_max_kg' => $c->peso_max_kg !== null ? (float) $c->peso_max_kg : null, 'monto_minimo' => (float) $c->monto_minimo,
                'usos_max_por_cliente' => $c->usos_max_por_cliente !== null ? (int) $c->usos_max_por_cliente : null],
            'descripcion' => $c->descripcion,
            ...($detalle ? [
                'precio_venta' => $c->precio_venta !== null ? (float) $c->precio_venta : null, 'factura_id' => $c->factura_id,
                /** Venta en mostrador (cobro en caja): cuándo, por qué medio y quién. */
                'venta' => ($v = DB::table('pago')->leftJoin('users', 'users.id', '=', 'pago.cobrado_por')->where('pago.cupon_id', $c->id)
                    ->where('pago.concepto', 'VENTA_CUPON')->where('pago.estado', 'CONFIRMADO')->first(['pago.medio', 'pago.importe', 'pago.pagado_en', 'users.name']))
                    ? ['medio' => $v->medio, 'importe' => (float) $v->importe, 'vendido_en' => Calendario::local($v->pagado_en), 'vendido_por' => $v->name] : null,
                'motivo_anulacion' => $c->motivo_anulacion,
                /** Para el gráfico de uso en el tiempo. */
                'uso_por_dia' => DB::table('cupon_uso')->where('cupon_id', $c->id)->whereNull('anulado_en')
                    ->when($soloCliente, fn ($q) => $q->where('cliente_id', $soloCliente))
                    ->selectRaw("to_char(usado_en at time zone 'America/La_Paz', 'YYYY-MM-DD') as fecha, sum(monto_aplicado) as monto, count(*) as usos")
                    ->groupBy('fecha')->orderBy('fecha')->get()->map(fn ($r) => ['fecha' => $r->fecha, 'monto' => (float) $r->monto, 'usos' => (int) $r->usos])->values(),
                'usos_detalle' => DB::table('cupon_uso as u')->join('guia', 'guia.id', '=', 'u.guia_id')->leftJoin('cliente', 'cliente.id', '=', 'u.cliente_id')
                    ->leftJoin('users', 'users.id', '=', 'u.usado_por')->where('u.cupon_id', $c->id)
                    ->when($soloCliente, fn ($q) => $q->where('u.cliente_id', $soloCliente))->orderByDesc('u.id')
                    ->get(['u.id', 'u.usado_en', 'u.monto_aplicado', 'u.anulado_en', 'u.motivo_anulacion', 'guia.id as guia_id', 'guia.numero', 'cliente.nombre as cliente', 'users.name as usuario'])
                    ->map(fn ($r) => ['id' => $r->id, 'fecha' => Calendario::local($r->usado_en), 'guia' => ['id' => $r->guia_id, 'numero' => $r->numero],
                        'cliente' => $r->cliente, 'monto' => (float) $r->monto_aplicado, 'usuario' => $r->usuario,
                        'anulado' => (bool) $r->anulado_en, 'motivo_anulacion' => $r->motivo_anulacion])->values(),
            ] : []),
        ];
    }

    // ---- interno ---------------------------------------------------------------------------

    private function fila(array $d, string $codigo, ?string $lote, User $u): array
    {
        return [
            'codigo' => $codigo, 'lote' => $lote, 'tipo' => $d['tipo'],
            'valor' => in_array($d['tipo'], ['SALDO', 'DESCUENTO'], true) ? ($d['valor'] ?? null) : null,
            'porcentaje' => $d['tipo'] === 'DESCUENTO' && empty($d['valor']) ? ($d['porcentaje'] ?? null) : null,
            'envios_incluidos' => $d['tipo'] === 'ENVIO' ? ($d['envios_incluidos'] ?? null) : null,
            'servicio_id' => $d['servicio_id'] ?? null, 'peso_max_kg' => $d['peso_max_kg'] ?? null, 'monto_minimo' => $d['monto_minimo'] ?? 0,
            'cliente_id' => $d['cliente_id'] ?? null, 'nit' => $d['nit'] ?? null, 'usos_max_por_cliente' => $d['usos_max_por_cliente'] ?? null,
            'vigente_desde' => $d['vigente_desde'], 'vigente_hasta' => $d['vigente_hasta'] ?? null,
            'modo_facturacion' => $d['modo_facturacion'] ?? self::MODO_SUGERIDO[$d['tipo']],
            'precio_venta' => $d['precio_venta'] ?? null, 'descripcion' => $d['descripcion'] ?? null,
            'emitido_por' => $u->id, 'created_at' => now()->format('Y-m-d H:i:s'),
        ];
    }

    private function exigirLibres(array $codigos): void
    {
        $usados = DB::table('cupon')->whereIn('codigo', $codigos)->limit(5)->pluck('codigo');
        if ($usados->isNotEmpty()) {
            throw ValidationException::withMessages(['codigo' => 'Ya existe un cupón con el código '.$usados->implode(', ').'.']);
        }
    }

    /** 8 caracteres sin los que se confunden (0/O, 1/I). */
    private function codigoNuevo(): string
    {
        do {
            $c = collect(range(1, 8))->map(fn () => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'[random_int(0, 31)])->implode('');
        } while (DB::table('cupon')->where('codigo', $c)->exists());

        return $c;
    }
}
