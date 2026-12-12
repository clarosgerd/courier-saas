<?php

namespace App\Actions\Mostrador;

use App\Actions\Facturacion\FacturarCobroAction;
use App\Events\GuiaStatusChanged;
use App\Jobs\SendWhatsAppPlantilla;
use App\Models\Branch;
use App\Models\Guia;
use App\Models\IntentoEntrega;
use App\Models\Pago;
use App\Models\Pieza;
use App\Models\User;
use App\Support\Air\AlmacenajeAereo;
use App\Support\Calendario\Calendario;
use App\Support\Log\DevolucionesCustodia;
use App\Support\Pagos\Cupones;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-21 Mostrador, entrega en ventanilla: el destinatario retira en la sucursal.
 *
 * - Solo guías de esta sucursal de retiro y ya disponibles (ALD "en almacén destino" o CUS "en
 *   custodia").
 * - Asegurado con CI del destinatario registrado: retira el destinatario, nadie más.
 * - Hay que leer TODAS las piezas (sus códigos) antes de entregar.
 * - Si estuvo en custodia (LOG-14), se cobra también el almacenaje acumulado (ALMACENAJE), que se
 *   factura junto con el envío por cobrar a quien retira; la custodia se cierra como RETIRADA.
 * - Cobra lo pendiente: el total si era "por cobrar" (COLLECT) y el monto contra entrega (COD).
 * - ADM-24: el flete se puede pagar con un cupón (`cobro.cupon`); lo que no cubre, con el medio.
 *
 * No pasa por `RecordGuiaEventoAction`: ese registra el cobro COD contra la jornada de un
 * MENSAJERO (y la abriría para quien atiende la ventanilla). Acá el cobro es de caja de mostrador.
 */
class EntregarEnVentanillaAction
{
    public const ESTADOS_DISPONIBLE = ['ALD', 'CUS'];

    /** Lo que hay que cobrar al entregar: [concepto => importe], sin lo ya cobrado. */
    /**
     * Lo que le falta pagar a una guía prepagada que ya tuvo algún pago o salió de una división (la
     * diferencia de tarifa queda por cobrar al entregar). Una prepagada sin pagos no: se cobra en
     * origen.
     */
    public static function diferenciaPrepago(Guia $guia): float
    {
        $pagado = (float) Pago::where('guia_id', $guia->id)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')->sum('importe');
        if ($pagado <= 0 && ! $guia->dividida_de_id) {
            return 0.0;
        }

        return max(0.0, round((float) $guia->importe_total - $pagado, 2));
    }

    public function pendienteDeCobro(Guia $guia): array
    {
        $pendiente = [];
        if (in_array($guia->modalidad_pago, ['PREPAGO', 'COD'], true) && ($resto = self::diferenciaPrepago($guia)) > 0) {
            $pendiente['FLETE'] = $resto;
        }
        if ($guia->modalidad_pago === 'COLLECT' && (float) $guia->importe_total > 0) {
            // Menos lo ya pagado del flete (p. ej. con un cupón).
            $pagado = (float) Pago::where('guia_id', $guia->id)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')->sum('importe');
            if (($resto = round((float) $guia->importe_total - $pagado, 2)) > 0) {
                $pendiente['FLETE'] = $resto;
            }
        }
        if ($guia->modalidad_pago === 'COD' && (float) $guia->monto_cod > 0) {
            $pendiente['COD'] = (float) $guia->monto_cod;
        }
        // LOG-14: almacenaje acumulado de la custodia vigente (días en custodia después de los gratis × tarifa del día).
        $custodia = DB::table('custodia')->where('guia_id', $guia->id)->where('estado', 'VIGENTE')->first();
        if ($custodia && ($cargo = DevolucionesCustodia::calculo($custodia)['cargo_acumulado']) > 0) {
            $pendiente['ALMACENAJE'] = $cargo;
        } elseif ($guia->tipo === 'AWB' && ($cargo = AlmacenajeAereo::calculo($guia)['cargo']) > 0) {
            // AIR-07: almacenaje en el aeropuerto de destino (por kg tarifable y por día, después de los gratis).
            $pendiente['ALMACENAJE'] = $cargo;
        }
        $cobrados = Pago::where('guia_id', $guia->id)->where('estado', 'CONFIRMADO')->where('concepto', '<>', 'FLETE')->pluck('concepto')->all();

        return array_diff_key($pendiente, array_flip($cobrados));
    }

    /** @return array{guia: Guia, intento: IntentoEntrega, pagos: list<Pago>, cambio: ?float} */
    public function entregar(Guia $guia, array $d, Branch $sucursal, User $cajero): array
    {
        if ((int) $guia->sucursal_retiro_id !== $sucursal->id) {
            throw ValidationException::withMessages(['guia' => 'Esta guía no se retira en esta sucursal.']);
        }
        Pieza::exigirNoRetenida($guia->id);
        if (! in_array($guia->estado, self::ESTADOS_DISPONIBLE, true)) {
            throw ValidationException::withMessages(['guia' => "La guía todavía no está disponible para retiro (estado {$guia->estado})."]);
        }

        $documentoDestinatario = $guia->destinatario['documento'] ?? null;
        if ($guia->asegurado && $documentoDestinatario && Str::upper(trim($d['receptor_doc'])) !== Str::upper(trim($documentoDestinatario))) {
            throw ValidationException::withMessages(['receptor_doc' => 'Es un envío asegurado: solo lo puede retirar el destinatario (CI '.$documentoDestinatario.').']);
        }

        $codigos = $guia->piezas->pluck('codigo')->map(fn ($c) => Str::upper($c))->sort()->values()->all();
        $leidas = collect($d['piezas'])->map(fn ($c) => Str::upper(trim($c)))->unique()->sort()->values()->all();
        if ($leidas !== $codigos) {
            $faltan = array_values(array_diff($codigos, $leidas));
            $sobran = array_values(array_diff($leidas, $codigos));
            throw ValidationException::withMessages(['piezas' => trim(
                ($faltan ? 'Falta leer: '.implode(', ', $faltan).'. ' : '').($sobran ? 'No son de esta guía: '.implode(', ', $sobran).'.' : '')
            )]);
        }

        $pendiente = $this->pendienteDeCobro($guia);
        $codigoCupon = $d['cobro']['cupon'] ?? null;
        if ($codigoCupon && empty($pendiente['FLETE'])) {
            throw ValidationException::withMessages(['cobro.cupon' => 'No hay flete por cobrar: el cupón no se puede usar.']);
        }
        $cubre = $codigoCupon ? app(Cupones::class)->previsualizar($codigoCupon, $pendiente['FLETE'], $guia->cliente_id, $guia->servicio_id,
            $guia->peso_tarifable_kg !== null ? (float) $guia->peso_tarifable_kg : null)['cubre'] : 0.0;
        $totalACobrar = round(array_sum($pendiente) - $cubre, 2);
        if ($totalACobrar > 0) {
            if (empty($d['cobro']['medio'])) {
                throw ValidationException::withMessages(['cobro.medio' => 'Hay Bs '.number_format($totalACobrar, 2, ',', '.').' por cobrar: indicá efectivo o QR.']);
            }
            if ($d['cobro']['medio'] === 'EFECTIVO' && (float) ($d['cobro']['recibido'] ?? 0) < $totalACobrar) {
                throw ValidationException::withMessages(['cobro.recibido' => 'Lo recibido no alcanza para los Bs '.number_format($totalACobrar, 2, ',', '.').' por cobrar.']);
            }
        }

        $resultado = DB::transaction(function () use ($guia, $d, $sucursal, $cajero, $pendiente, $totalACobrar, $codigoCupon) {
            $pagos = [];
            if ($codigoCupon) {
                $pagos[] = $cupon = app(Cupones::class)->aplicar($codigoCupon, $guia, $cajero, $sucursal->id, $d['factura'] ?? null);
                $pendiente['FLETE'] = round($pendiente['FLETE'] - (float) $cupon->importe, 2);
                $pendiente = array_filter($pendiente, fn ($v) => $v > 0);
            }
            foreach ($pendiente as $concepto => $importe) {
                $pagos[] = Pago::create([
                    'cliente_id' => $guia->cliente_id, 'guia_id' => $guia->id, 'concepto' => $concepto,
                    'medio' => $d['cobro']['medio'], 'importe' => $importe, 'estado' => 'CONFIRMADO',
                    // `referencia_externa` es única por medio: solo el primer pago lleva la del QR.
                    'referencia_externa' => collect($pagos)->where('medio', '<>', 'CUPON')->isEmpty() ? ($d['cobro']['referencia'] ?? null) : null,
                    'cobrado_por' => $cajero->id, 'sucursal_id' => $sucursal->id, 'pagado_en' => now(),
                ]);
            }

            // ADM-13: un "por cobrar" se factura a quien paga al retirar (el COD no se factura: es la mercadería).
            // El almacenaje es un servicio: va en la misma factura que el envío por cobrar.
            $facturable = round(($pendiente['FLETE'] ?? 0) + ($pendiente['ALMACENAJE'] ?? 0), 2);
            if ($facturable > 0) {
                (new FacturarCobroAction)->facturar($guia, $facturable, $d['factura'] ?? null, [
                    'nit_ci' => $guia->destinatario['documento'] ?? null,
                    'razon_social' => $guia->destinatario['nombre'] ?? null,
                ], $cajero, $sucursal->id, $d['cobro']['medio'], [
                    'FLETE' => $pendiente['FLETE'] ?? 0, 'ALMACENAJE' => $pendiente['ALMACENAJE'] ?? 0,
                ]);
            }

            $intento = IntentoEntrega::create([
                'modo' => 'VENTANILLA', 'sucursal_id' => $sucursal->id, 'atendido_por' => $cajero->id, 'guia_id' => $guia->id,
                'resultado' => 'ENTREGADO', 'observaciones' => $d['observaciones'] ?? null,
                'receptor_nombre' => $d['receptor_nombre'], 'receptor_doc' => $d['receptor_doc'],
                'receptor_parentesco' => $d['receptor_parentesco'] ?? null, 'ocurrido_en' => now(),
            ]);

            $estadoAnterior = $guia->estado;
            foreach ($guia->piezas as $pieza) {
                $guia->eventos()->create([
                    'pieza_id' => $pieza->id, 'estado' => 'ENT', 'ocurrido_en' => now(), 'user_id' => $cajero->id,
                    'descripcion' => "Entregado en ventanilla a {$d['receptor_nombre']}",
                    'referencia' => array_filter(['pod_photo_url' => $d['foto_url'] ?? null, 'signature_url' => $d['firma_url'] ?? null,
                        'documento_url' => $d['documento_url'] ?? null]) ?: null,
                ]);
            }
            $guia->update(['estado' => 'ENT']); // entregada_en lo pone Guia::booted()

            return [
                'guia' => $guia->fresh(), 'intento' => $intento, 'pagos' => $pagos, 'estado_anterior' => $estadoAnterior,
                'cambio' => $totalACobrar > 0 && $d['cobro']['medio'] === 'EFECTIVO' ? round((float) $d['cobro']['recibido'] - $totalACobrar, 2) : null,
            ];
        });

        GuiaStatusChanged::dispatch($resultado['guia'], $resultado['estado_anterior']);
        // LOG-14: si estaba en custodia, se cierra como retirada (con su cargo por almacenaje).
        app(DevolucionesCustodia::class)->cerrarCustodia($resultado['guia'], 'RETIRADA', $cajero, "Retirada por {$d['receptor_nombre']}");

        $celular = $guia->destinatario['telefono'] ?? null;
        if (! empty($d['enviar_constancia']) && $celular) {
            SendWhatsAppPlantilla::dispatch($celular, 'plantilla_constancia_entrega', [
                (string) $guia->numero, $d['receptor_nombre'], now(Calendario::ZONA)->format('d/m/Y H:i'),
            ]);
        }

        return $resultado;
    }
}
