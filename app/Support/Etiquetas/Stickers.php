<?php

namespace App\Support\Etiquetas;

use App\Models\Pieza;
use App\Models\User;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-27 Stickers prenumerados y StageMESSENGER · MSG-22 "Usar sticker de mi kit".
 *
 * Se manda a fabricar un lote (formato 10×5, 10×10 o 10×15) con una serie que no se superpone con
 * otra; al recibirlo se divide en rollos (L0001-R001…) que se asignan a un mensajero o a una sucursal.
 * El código del sticker es SIGLA-E + serie de 9 dígitos + dígito verificador (BCP-E000000005-5). Si
 * falla la impresora, el mensajero pega un sticker de su rollo y lo escanea: queda vinculado a la
 * pieza (y se lee igual que su código del sistema).
 */
class Stickers
{
    public const FORMATOS = ['10X5', '10X10', '10X15'];

    public static function codigo(int $serie): string
    {
        return self::sigla().'-E'.str_pad((string) $serie, 9, '0', STR_PAD_LEFT).'-'.($serie % 7);
    }

    /** La serie si el código es válido (dígito verificador incluido); si no, null. */
    public static function serie(string $codigo): ?int
    {
        if (! preg_match('/^([A-Z]{3})-E(\d{9})-(\d)$/', strtoupper(trim($codigo)), $m)) {
            return null;
        }

        return (int) $m[2] % 7 === (int) $m[3] && $m[1] === self::sigla() ? (int) $m[2] : null;
    }

    // ---- Lotes (pedidos de fabricación) ----------------------------------------------------

    /** El rango que tendría un pedido nuevo de esa cantidad ("del 251 al 750"). */
    public function propuesta(int $cantidad): array
    {
        $desde = (int) DB::table('lote_etiquetas')->where('estado', '<>', 'ANULADO')->max('serie_hasta') + 1;

        return ['serie_desde' => $desde, 'serie_hasta' => $desde + $cantidad - 1, 'primer_codigo' => self::codigo($desde), 'ultimo_codigo' => self::codigo($desde + $cantidad - 1)];
    }

    public function crearLote(array $d, User $u): object
    {
        return DB::transaction(function () use ($d, $u) {
            DB::statement('LOCK TABLE lote_etiquetas IN SHARE ROW EXCLUSIVE MODE');
            $p = $this->propuesta((int) $d['cantidad']);
            $id = DB::table('lote_etiquetas')->insertGetId([
                'numero' => (int) DB::table('lote_etiquetas')->max('numero') + 1, 'formato' => $d['formato'],
                'serie_desde' => $p['serie_desde'], 'serie_hasta' => $p['serie_hasta'], 'por_rollo' => $d['por_rollo'],
                'proveedor' => $d['proveedor'] ?? null, 'costo_total' => $d['costo_total'] ?? null, 'observaciones' => $d['observaciones'] ?? null,
                'solicitado_por' => $u->id, 'created_at' => now()->format('Y-m-d H:i:s'),
            ]);

            return $this->lote($id);
        });
    }

    public function enviar(int $id): object
    {
        $l = $this->lote($id);
        $l->estado === 'BORRADOR' ?: throw ValidationException::withMessages(['lote' => 'Solo se envía a la imprenta un pedido en borrador.']);
        DB::table('lote_etiquetas')->where('id', $id)->update(['estado' => 'EN_IMPRENTA', 'enviado_en' => now()->format('Y-m-d H:i:s')]);

        return $this->lote($id);
    }

    /** "Recibir lote": crea los rollos (L0001-R001 …) en almacén. */
    public function recibir(int $id): object
    {
        return DB::transaction(function () use ($id) {
            $l = DB::table('lote_etiquetas')->lockForUpdate()->find($id) ?? abort(404);
            in_array($l->estado, ['BORRADOR', 'EN_IMPRENTA'], true) ?: throw ValidationException::withMessages(['lote' => "El lote {$l->numero} ya fue recibido o anulado."]);
            $filas = [];
            for ($desde = (int) $l->serie_desde, $n = 1; $desde <= $l->serie_hasta; $desde += $l->por_rollo, $n++) {
                $filas[] = ['lote_id' => $l->id, 'codigo' => self::codigoRollo((int) $l->numero, $n), 'serie_desde' => $desde, 'serie_hasta' => min($desde + $l->por_rollo - 1, (int) $l->serie_hasta)];
            }
            DB::table('rollo_etiquetas')->insert($filas);
            DB::table('lote_etiquetas')->where('id', $id)->update(['estado' => 'RECIBIDO', 'recibido_en' => now()->format('Y-m-d H:i:s')]);

            return $this->lote($id);
        });
    }

    public function anularLote(int $id, string $motivo): object
    {
        $l = $this->lote($id);
        in_array($l->estado, ['BORRADOR', 'EN_IMPRENTA'], true) ?: throw ValidationException::withMessages(['lote' => 'Solo se anula un pedido que todavía no se recibió.']);
        DB::table('lote_etiquetas')->where('id', $id)->update(['estado' => 'ANULADO', 'observaciones' => trim(($l->observaciones ? $l->observaciones."\n" : '').'Anulado: '.$motivo)]);

        return $this->lote($id);
    }

    /** "Archivo para la imprenta": todos los códigos con su rollo, en orden. */
    public function archivo(object $l): \Generator
    {
        for ($s = (int) $l->serie_desde; $s <= $l->serie_hasta; $s++) {
            yield ['rollo' => self::codigoRollo((int) $l->numero, intdiv($s - (int) $l->serie_desde, (int) $l->por_rollo) + 1), 'serie' => $s, 'codigo' => self::codigo($s)];
        }
    }

    // ---- Rollos ----------------------------------------------------------------------------

    public function asignar(int $id, ?int $userId, ?int $sucursalId, User $u): object
    {
        $r = $this->rollo($id);
        in_array($r->estado, ['EN_ALMACEN', 'ASIGNADO'], true) ?: throw ValidationException::withMessages(['rollo' => "El rollo {$r->codigo} está ".mb_strtolower(str_replace('_', ' ', $r->estado)).'.']);
        ($userId || $sucursalId) ?: throw ValidationException::withMessages(['user_id' => 'Indicá el mensajero o la sucursal.']);
        DB::table('rollo_etiquetas')->where('id', $id)->update(['estado' => 'ASIGNADO', 'user_id' => $userId, 'sucursal_id' => $userId ? null : $sucursalId,
            'asignado_por' => $u->id, 'asignado_en' => now()->format('Y-m-d H:i:s')]);

        return $this->rollo($id);
    }

    public function devolver(int $id): object
    {
        $r = $this->rollo($id);
        $r->estado === 'ASIGNADO' ?: throw ValidationException::withMessages(['rollo' => 'El rollo no está asignado.']);
        DB::table('rollo_etiquetas')->where('id', $id)->update(['estado' => 'EN_ALMACEN', 'user_id' => null, 'sucursal_id' => null, 'asignado_en' => null]);

        return $this->rollo($id);
    }

    /** Rollo perdido: los stickers que no se usaron quedan anulados (ya no se pueden vincular). */
    public function perdido(int $id, ?string $observacion): object
    {
        $r = $this->rollo($id);
        in_array($r->estado, ['EN_ALMACEN', 'ASIGNADO'], true) ?: throw ValidationException::withMessages(['rollo' => 'Ese rollo ya no está en uso.']);
        DB::table('rollo_etiquetas')->where('id', $id)->update(['estado' => 'PERDIDO', 'observacion' => $observacion]);

        return $this->rollo($id);
    }

    /** Los rollos de un mensajero (o de su sucursal) que puede usar, con lo que le queda. */
    public function rollosDe(User $u): Collection
    {
        $sucursales = $u->sucursales()->pluck('branches.id');

        return DB::table('rollo_etiquetas')->where('estado', 'ASIGNADO')
            ->where(fn ($q) => $q->where('user_id', $u->id)->orWhere(fn ($w) => $w->whereNull('user_id')->whereIn('sucursal_id', $sucursales)))
            ->orderBy('codigo')->get()->map(fn ($r) => $this->rolloJson($r));
    }

    // ---- Uso -------------------------------------------------------------------------------

    /**
     * Pega un sticker del kit en una pieza: valida el código (dígito verificador), que el rollo esté
     * asignado al mensajero (o a su sucursal) y que no se haya usado. Devuelve el código vinculado.
     */
    public function usar(string $codigo, Pieza $pieza, User $u): string
    {
        $codigo = strtoupper(trim($codigo));
        $no = fn (string $m) => throw ValidationException::withMessages(['codigo' => $m]);
        $serie = self::serie($codigo) ?? $no('Código no válido: revisa el dígito.');

        return DB::transaction(function () use ($codigo, $serie, $pieza, $u, $no) {
            $p = Pieza::lockForUpdate()->findOrFail($pieza->id);
            $r = DB::table('rollo_etiquetas')->where('serie_desde', '<=', $serie)->where('serie_hasta', '>=', $serie)->lockForUpdate()->first()
                ?? $no("El sticker {$codigo} no pertenece a ningún lote recibido.");
            $sucursales = $u->sucursales()->pluck('branches.id')->all();
            $esSuyo = $r->estado === 'ASIGNADO' && ((int) $r->user_id === $u->id || (! $r->user_id && in_array((int) $r->sucursal_id, $sucursales, true)));
            $esSuyo ?: $no("Ese rollo no está asignado a ti ({$r->codigo}).");
            if ($p->etiqueta_estado === 'PRENUMERADA') {
                $no("La pieza {$p->codigo} ya tiene el sticker {$p->etiqueta_codigo}.");
            }
            if ($usado = DB::table('etiqueta_uso')->join('pieza', 'pieza.id', '=', 'etiqueta_uso.pieza_id')->where('etiqueta_uso.serie', $serie)->value('pieza.codigo')) {
                $no("Ese sticker ya se usó en la pieza {$usado}.");
            }
            DB::table('etiqueta_uso')->insert(['serie' => $serie, 'codigo' => $codigo, 'rollo_id' => $r->id, 'pieza_id' => $p->id, 'usado_por' => $u->id, 'usado_en' => now()->format('Y-m-d H:i:s')]);
            $p->update(['etiqueta_estado' => 'PRENUMERADA', 'etiqueta_codigo' => $codigo, 'etiqueta_impresa' => true]);
            // Si tenía el número escrito a mano, el sticker del kit lo regulariza.
            DB::table('etiqueta_manual')->where('pieza_id', $p->id)->whereNull('regularizada_en')->update(['regularizada_en' => now()->format('Y-m-d H:i:s'), 'forma' => 'STICKER_KIT']);
            if (DB::table('etiqueta_uso')->where('rollo_id', $r->id)->count() >= $r->serie_hasta - $r->serie_desde + 1) {
                DB::table('rollo_etiquetas')->where('id', $r->id)->update(['estado' => 'AGOTADO']);
            }

            return $codigo;
        });
    }

    // ---- Consulta --------------------------------------------------------------------------

    /** Consumo por lote y la alerta de pocos rollos en almacén. */
    public function consumo(): array
    {
        $lotes = DB::table('lote_etiquetas')->where('estado', 'RECIBIDO')->orderBy('numero')->get()->map(fn ($l) => $this->loteJson($l))->values();
        $enAlmacen = DB::table('rollo_etiquetas')->where('estado', 'EN_ALMACEN')->count();
        $minimo = (int) ParametrosEmpresa::valor('etiquetas', 'rollos_minimos_almacen');

        return ['lotes' => $lotes, 'rollos_en_almacen' => $enAlmacen, 'rollos_minimos' => $minimo,
            'alerta' => $enAlmacen <= $minimo ? "Quedan {$enAlmacen} rollos en almacén: haz un pedido nuevo." : null];
    }

    public function lote(int $id): object
    {
        return DB::table('lote_etiquetas')->find($id) ?? abort(404);
    }

    public function rollo(int $id): object
    {
        return DB::table('rollo_etiquetas')->find($id) ?? abort(404);
    }

    public function loteJson(object $l): array
    {
        $usados = DB::table('etiqueta_uso')->join('rollo_etiquetas', 'rollo_etiquetas.id', '=', 'etiqueta_uso.rollo_id')
            ->where('rollo_etiquetas.lote_id', $l->id)->where('etiqueta_uso.estado', 'USADA')->count();
        $rollos = DB::table('rollo_etiquetas')->where('lote_id', $l->id)->selectRaw('estado, count(*) n')->groupBy('estado')->pluck('n', 'estado');

        return [
            'id' => $l->id, 'numero' => (int) $l->numero, 'formato' => $l->formato, 'serie_desde' => (int) $l->serie_desde, 'serie_hasta' => (int) $l->serie_hasta,
            'cantidad' => (int) $l->cantidad, 'por_rollo' => (int) $l->por_rollo, 'primer_codigo' => self::codigo((int) $l->serie_desde), 'ultimo_codigo' => self::codigo((int) $l->serie_hasta),
            'proveedor' => $l->proveedor, 'costo_total' => $l->costo_total !== null ? (float) $l->costo_total : null, 'estado' => $l->estado,
            'creado_en' => substr((string) $l->created_at, 0, 16), 'enviado_en' => $l->enviado_en ? substr((string) $l->enviado_en, 0, 16) : null,
            'recibido_en' => $l->recibido_en ? substr((string) $l->recibido_en, 0, 16) : null, 'observaciones' => $l->observaciones,
            'rollos' => ['total' => (int) $rollos->sum(), 'en_almacen' => (int) ($rollos['EN_ALMACEN'] ?? 0), 'asignados' => (int) ($rollos['ASIGNADO'] ?? 0),
                'agotados' => (int) ($rollos['AGOTADO'] ?? 0), 'perdidos' => (int) ($rollos['PERDIDO'] ?? 0)],
            'usados' => $usados, 'disponibles' => $l->estado === 'RECIBIDO' ? (int) $l->cantidad - $usados : 0,
        ];
    }

    public function rolloJson(object $r): array
    {
        $total = (int) $r->serie_hasta - (int) $r->serie_desde + 1;
        $usados = DB::table('etiqueta_uso')->where('rollo_id', $r->id)->where('estado', 'USADA')->count();

        return [
            'id' => $r->id, 'codigo' => $r->codigo, 'lote_id' => $r->lote_id, 'desde' => self::codigo((int) $r->serie_desde), 'hasta' => self::codigo((int) $r->serie_hasta),
            'estado' => $r->estado, 'usados' => $usados, 'disponibles' => in_array($r->estado, ['PERDIDO', 'ANULADO'], true) ? 0 : $total - $usados, 'total' => $total,
            'asignado_a' => $r->user_id ? ['tipo' => 'MENSAJERO', 'id' => $r->user_id, 'nombre' => DB::table('users')->where('id', $r->user_id)->value('name')]
                : ($r->sucursal_id ? ['tipo' => 'SUCURSAL', 'id' => $r->sucursal_id, 'nombre' => DB::table('branches')->where('id', $r->sucursal_id)->value('name')] : null),
            'asignado_en' => $r->asignado_en ? substr((string) $r->asignado_en, 0, 16) : null, 'observacion' => $r->observacion,
        ];
    }

    private static function codigoRollo(int $lote, int $n): string
    {
        return 'L'.str_pad((string) $lote, 4, '0', STR_PAD_LEFT).'-R'.str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    private static function sigla(): string
    {
        return tenant()?->siglaOperativa() ?? 'EMP';
    }
}
