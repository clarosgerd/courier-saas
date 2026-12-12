<?php

namespace App\Support\Log;

use App\Jobs\EnviarFacturaErp;
use App\Models\AjusteGuia;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\User;
use App\Support\Calendario\Calendario;
use App\Support\Tarifas\TarifaResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-07 Re-peso y ajuste (F2): en el almacén se mide de nuevo una pieza (balanza o a
 * mano) y se compara con lo declarado.
 *
 * - Calcular: peso tarifable e importe con las medidas nuevas, sin guardar ("+ Bs 15,00").
 * - Registrar ajuste: la pieza queda con lo medido y la guía con su importe nuevo (cargos
 *   recalculados) y un `ajuste_guia` con antes/después y la foto. Si el importe sube, se le cobra al
 *   cliente: si la guía ya se facturó, nota de débito por la diferencia (va a ERPbo); si no, y el
 *   cliente es de crédito, cargo en su cuenta corriente; si no, la diferencia queda en el total que se
 *   cobra (por cobrar o al contado).
 * - Sin ajuste (con motivo): queda registrada la medición, sin tocar la guía.
 */
class RePeso
{
    public function __construct(private TarifaResolver $tarifas, private AlmacenLog $almacen) {}

    public function pieza(string $codigo): Pieza
    {
        return Pieza::with('guia')->whereRaw('upper(codigo) = upper(?)', [trim($codigo)])->first()
            ?? throw ValidationException::withMessages(['codigo' => 'Código desconocido.']);
    }

    /** Lo declarado de la pieza y lo que hoy se cobra por la guía. */
    public function declarado(Pieza $p): array
    {
        $g = $p->guia;

        return [
            'pieza' => ['id' => $p->id, 'codigo' => $p->codigo, 'peso_kg' => $this->num($p->peso_kg), 'largo_cm' => $this->num($p->largo_cm),
                'ancho_cm' => $this->num($p->ancho_cm), 'alto_cm' => $this->num($p->alto_cm)],
            'guia' => ['id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado, 'modalidad_pago' => $g->modalidad_pago,
                'peso_tarifable_kg' => $this->num($g->peso_tarifable_kg), 'importe_total' => (float) $g->importe_total,
                'facturada' => $this->facturaDe($g) !== null],
            /** Ajustes ya registrados de esta pieza. */
            'ajustes' => AjusteGuia::where('pieza_id', $p->id)->orderBy('id')->get()->map(fn (AjusteGuia $a) => [
                'id' => $a->id, 'estado' => $a->estado, 'diferencia' => (float) $a->diferencia_importe, 'nuevo' => $a->valor_nuevo,
                'registrado_en' => Calendario::local($a->getRawOriginal('registrado_en')),
            ])->values()->all(),
        ];
    }

    /**
     * Importe con las medidas nuevas, sin guardar.
     *
     * @param  array{peso_kg: float, largo_cm?: ?float, ancho_cm?: ?float, alto_cm?: ?float}  $m
     * @return array{antes: float, ahora: float, diferencia: float, peso_tarifable_antes: float|null, peso_tarifable_ahora: float, calculo: array}
     */
    public function calcular(Pieza $p, array $m): array
    {
        $g = $p->guia->fresh(['piezas', 'cliente', 'servicio', 'sucursalOrigen']);
        $piezas = $g->piezas->map(fn (Pieza $x) => $x->id === $p->id ? (clone $x)->forceFill([
            'peso_kg' => $m['peso_kg'], 'largo_cm' => $m['largo_cm'] ?? null, 'ancho_cm' => $m['ancho_cm'] ?? null, 'alto_cm' => $m['alto_cm'] ?? null,
        ]) : $x);
        $calculo = $this->tarifas->resolve($g->setRelation('piezas', $piezas));
        $antes = round((float) $g->importe_total, 2);
        $ahora = round($calculo['flete'] + $calculo['recargos'] + (float) $g->importe_seguro, 2);

        return ['antes' => $antes, 'ahora' => $ahora, 'diferencia' => round($ahora - $antes, 2),
            'peso_tarifable_antes' => $this->num($g->peso_tarifable_kg), 'peso_tarifable_ahora' => (float) $calculo['peso_tarifable_kg'], 'calculo' => $calculo];
    }

    /** "Registrar ajuste". */
    public function ajustar(Pieza $p, array $m, ?UploadedFile $foto, User $u, int $sucursalId): AjusteGuia
    {
        $r = $this->calcular($p, $m);
        $g = $p->guia;
        $antes = $this->medidas($p);

        return DB::transaction(function () use ($p, $m, $foto, $u, $sucursalId, $r, $g, $antes) {
            $p->update(['peso_kg' => $m['peso_kg'], 'largo_cm' => $m['largo_cm'] ?? null, 'ancho_cm' => $m['ancho_cm'] ?? null, 'alto_cm' => $m['alto_cm'] ?? null]);
            $c = $r['calculo'];
            $g->update(['importe_flete' => $c['flete'], 'importe_recargos' => $c['recargos'], 'importe_total' => $r['ahora'],
                'peso_real_kg' => round((float) Pieza::where('guia_id', $g->id)->sum('peso_kg'), 2),
                'peso_volumetrico_kg' => $c['peso_volumetrico_kg'], 'peso_tarifable_kg' => $c['peso_tarifable_kg']]);
            $g->cargos()->where('concepto', '<>', 'SEGURO')->where('concepto', '<>', 'ALMACENAJE')->delete();
            if ($c['flete'] > 0) {
                $g->cargos()->create(['concepto' => 'FLETE', 'importe' => $c['flete']]);
            }
            foreach ($c['detalle_recargos'] as $rec) {
                $g->cargos()->create(['concepto' => $rec['concepto'], 'importe' => $rec['importe']]);
            }
            $ajuste = AjusteGuia::create([
                'guia_id' => $g->id, 'pieza_id' => $p->id, 'tipo' => (float) ($antes['peso_kg'] ?? 0) !== (float) $m['peso_kg'] ? 'PESO' : 'MEDIDAS',
                'valor_anterior' => $antes + ['peso_tarifable_kg' => $r['peso_tarifable_antes'], 'importe_total' => $r['antes']],
                'valor_nuevo' => $this->medidas($p->fresh()) + ['peso_tarifable_kg' => $r['peso_tarifable_ahora'], 'importe_total' => $r['ahora']],
                'diferencia_importe' => $r['diferencia'], 'foto_url' => $foto?->store("repeso/{$g->id}", 'local'),
                'registrado_por' => $u->id, 'registrado_en' => now()->format('Y-m-d H:i:s'),
            ]);
            if ($r['diferencia'] > 0) {
                $this->cobrar($g->fresh('cliente'), $ajuste, $r['diferencia'], $u, $sucursalId);
            }

            return $ajuste->fresh();
        });
    }

    /** "Sin ajuste" con motivo: queda la medición registrada y la guía no cambia. */
    public function sinAjuste(Pieza $p, array $m, string $motivo, ?UploadedFile $foto, User $u): AjusteGuia
    {
        $r = $this->calcular($p, $m);

        return AjusteGuia::create([
            'guia_id' => $p->guia_id, 'pieza_id' => $p->id, 'tipo' => 'OTRO',
            'valor_anterior' => $this->medidas($p) + ['importe_total' => $r['antes']],
            'valor_nuevo' => $m + ['importe_total' => $r['ahora'], 'sin_ajuste' => true, 'motivo' => $motivo],
            'diferencia_importe' => 0, 'foto_url' => $foto?->store("repeso/{$p->guia_id}", 'local'),
            'estado' => 'ANULADO', 'registrado_por' => $u->id, 'registrado_en' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function cobrar(Guia $g, AjusteGuia $ajuste, float $diferencia, User $u, int $sucursalId): void
    {
        $texto = "Ajuste por re-peso de la guía {$g->numero}";
        if ($origen = $this->facturaDe($g)) {
            // Ya facturada: nota de débito por la diferencia, a los mismos datos de la factura.
            $nota = Factura::create(['cliente_id' => $origen->cliente_id, 'sucursal_id' => $sucursalId, 'nit_ci' => $origen->nit_ci, 'razon_social' => $origen->razon_social,
                'tipo' => 'NOTA_DEBITO', 'factura_origen_id' => $origen->id, 'importe_total' => $diferencia, 'estado' => 'PENDIENTE', 'created_by' => $u->id]);
            $nota->guias()->attach($g->id, ['importe' => $diferencia]);
            $nota->agregarLinea('AJUSTE', $diferencia, $g);
            EnviarFacturaErp::dispatch($nota->id)->afterCommit();
            $ajuste->update(['estado' => 'FACTURADO', 'factura_id' => $nota->id]);

            return;
        }
        if ($g->modalidad_pago === 'CREDITO' && $g->cliente) {
            CuentaCorrienteMov::create(['cliente_id' => $g->cliente_id, 'tipo' => 'CARGO', 'guia_id' => $g->id, 'importe' => $diferencia,
                'vence_en' => now()->addDays((int) ($g->cliente->dias_credito ?? 0))->toDateString(), 'descripcion' => $texto, 'fecha' => now()]);
        }
        // Al contado o por cobrar sin facturar: la diferencia ya está en el total que se cobra.
    }

    private function facturaDe(Guia $g): ?Factura
    {
        return Factura::whereIn('id', DB::table('factura_guia')->where('guia_id', $g->id)->select('factura_id'))
            ->whereIn('tipo', ['INDIVIDUAL', 'AGRUPADA'])->where('estado', '<>', 'ANULADA')->latest('id')->first();
    }

    private function medidas(Pieza $p): array
    {
        return ['peso_kg' => $this->num($p->peso_kg), 'largo_cm' => $this->num($p->largo_cm), 'ancho_cm' => $this->num($p->ancho_cm), 'alto_cm' => $this->num($p->alto_cm)];
    }

    private function num($v): ?float
    {
        return $v !== null ? (float) $v : null;
    }
}
