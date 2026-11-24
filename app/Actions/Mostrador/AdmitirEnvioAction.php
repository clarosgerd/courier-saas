<?php

namespace App\Actions\Mostrador;

use App\Actions\CreateGuiaAction;
use App\Actions\Facturacion\FacturarCobroAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Pieza;
use App\Models\Servicio;
use App\Models\User;
use App\Support\Seguros\SeguroResolver;
use App\Support\Tarifas\TarifaResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-20 Mostrador, admisión rápida: el cliente trae el paquete, se registra la guía
 * (canal MOSTRADOR → estado REC "Recogido"), se cobra y se imprime.
 *
 * Modalidades:
 * - PREPAGO: se cobra el total ahora (efectivo con cambio, o QR).
 * - COD: el flete se cobra ahora y el monto contra entrega se cobra al destinatario.
 * - COLLECT (por cobrar): no se cobra nada ahora; el total se cobra al entregar.
 * - CREDITO: va a la cuenta corriente del cliente (si su crédito lo permite).
 *
 * Todo en una transacción: si el cobro no cierra, la guía no queda creada a medias.
 */
class AdmitirEnvioAction
{
    public function __construct(
        private CreateGuiaAction $guias = new CreateGuiaAction,
        private TarifaResolver $tarifas = new TarifaResolver,
        private SeguroResolver $seguros = new SeguroResolver,
        private FacturarCobroAction $facturacion = new FacturarCobroAction,
    ) {}

    /** Precio antes de admitir: flete + recargos + seguro, con el mismo motor que la guía real. */
    public function cotizar(array $d, Branch $sucursal): array
    {
        $guia = new Guia([
            'cliente_id' => $d['cliente_id'], 'servicio_id' => $d['servicio_id'],
            'ciudad_origen_id' => $sucursal->ciudad_id, 'ciudad_destino_id' => $this->ciudadDestinoId($d),
            'modalidad_pago' => $d['modalidad_pago'], 'monto_cod' => $d['monto_cod'] ?? 0,
            // Para el recargo "zona extendida": dónde se entrega (dirección registrada o punto).
            'direccion_entrega_id' => $d['destinatario']['direccion_id'] ?? null,
            'punto_entrega' => $this->punto($d),
        ]);
        $guia->setRelation('piezas', collect([new Pieza([
            'peso_kg' => $d['pieza']['peso_kg'], 'largo_cm' => $d['pieza']['largo_cm'] ?? null,
            'ancho_cm' => $d['pieza']['ancho_cm'] ?? null, 'alto_cm' => $d['pieza']['alto_cm'] ?? null,
        ])]));
        $guia->setRelation('cliente', Cliente::find($d['cliente_id']));
        $guia->setRelation('servicio', Servicio::find($d['servicio_id']));

        $calculo = $this->tarifas->resolve($guia);
        $seguro = ! empty($d['seguro']) ? $this->seguros->calcularPrima($d['seguro']['categoria'], (float) $d['seguro']['valor_asegurado'])['prima'] : 0.0;

        return [
            'tiene_tarifa' => $calculo['flete'] > 0,
            'flete' => $calculo['flete'],
            'recargos' => $calculo['detalle_recargos'],
            'importe_recargos' => $calculo['recargos'],
            'seguro' => $seguro,
            'total' => round($calculo['flete'] + $calculo['recargos'] + $seguro, 2),
            'peso_tarifable_kg' => $calculo['peso_tarifable_kg'],
            'monto_cod' => (float) ($d['monto_cod'] ?? 0),
        ];
    }

    /** @return array{guia: Guia, pago: ?Pago, cambio: ?float, cotizacion: array} */
    public function admitir(array $d, Branch $sucursal, User $cajero): array
    {
        $cotizacion = $this->cotizar($d, $sucursal);
        if (! $cotizacion['tiene_tarifa']) {
            throw ValidationException::withMessages(['servicio_id' => 'No hay tarifa vigente para esa ruta y servicio: no se puede cobrar el envío.']);
        }

        $cliente = Cliente::findOrFail($d['cliente_id']);
        $modalidad = $d['modalidad_pago'];
        $cobraAhora = in_array($modalidad, ['PREPAGO', 'COD'], true) ? $cotizacion['total'] : 0.0;

        if ($cobraAhora > 0) {
            $this->exigirCobro($d['cobro'] ?? null, $cobraAhora);
        }
        if ($modalidad === 'CREDITO') {
            $this->exigirCredito($cliente, $cotizacion['total']);
        }

        return DB::transaction(function () use ($d, $sucursal, $cajero, $cliente, $modalidad, $cobraAhora, $cotizacion) {
            $destino = Ciudad::findOrFail($this->ciudadDestinoId($d));
            $guia = $this->guias->handle([
                'canal' => 'MOSTRADOR',
                'cliente_id' => $cliente->id,
                'branch_id' => $sucursal->id,
                'servicio_id' => $d['servicio_id'],
                'sender_name' => $cliente->razon_social ?: $cliente->nombre,
                'sender_phone' => $cliente->celular ?? '',
                'sender_address' => $sucursal->address,
                'recipient_name' => $d['destinatario']['nombre'],
                'recipient_phone' => $d['destinatario']['celular'],
                'recipient_address' => $d['destinatario']['direccion'] ?? 'Retira en sucursal',
                'recipient_doc' => $d['destinatario']['documento'] ?? null,
                'contacto_destino_id' => $d['destinatario']['contacto_id'] ?? null,
                'direccion_entrega_id' => $d['destinatario']['direccion_id'] ?? null,
                'punto_entrega' => isset($d['destinatario']['lat'], $d['destinatario']['lng']) ? [(float) $d['destinatario']['lng'], (float) $d['destinatario']['lat']] : null,
                'sucursal_retiro_id' => $d['retira_en_sucursal_id'] ?? null,
                'origin_city' => Ciudad::whereKey($sucursal->ciudad_id)->value('nombre'),
                'destination_city' => $destino->nombre,
                'weight_kg' => $d['pieza']['peso_kg'],
                'length_cm' => $d['pieza']['largo_cm'] ?? null,
                'width_cm' => $d['pieza']['ancho_cm'] ?? null,
                'height_cm' => $d['pieza']['alto_cm'] ?? null,
                'modalidad_pago' => $modalidad,
                'cod_amount' => $d['monto_cod'] ?? 0,
                'seguro' => $d['seguro'] ?? null,
            ]);

            $pago = null;
            $factura = null;
            $cambio = null;
            if ($cobraAhora > 0) {
                $total = (float) $guia->importe_total; // lo que quedó en la guía (mismo cálculo que la cotización)
                $pago = Pago::create([
                    'cliente_id' => $cliente->id, 'guia_id' => $guia->id, 'concepto' => 'FLETE',
                    'medio' => $d['cobro']['medio'], 'importe' => $total, 'estado' => 'CONFIRMADO',
                    'referencia_externa' => $d['cobro']['referencia'] ?? null,
                    'cobrado_por' => $cajero->id, 'sucursal_id' => $sucursal->id, 'pagado_en' => now(),
                ]);
                if ($d['cobro']['medio'] === 'EFECTIVO') {
                    $cambio = round((float) $d['cobro']['recibido'] - $total, 2);
                }

                // ADM-13: el flete cobrado se factura al remitente (se envía a ERPbo en cola).
                $factura = $this->facturacion->facturar($guia, $total, $d['factura'] ?? null, [
                    'cliente_id' => $cliente->id,
                    'nit_ci' => $cliente->tipo_persona === 'CORPORATIVO' ? $cliente->nit : $cliente->nro_documento,
                    'razon_social' => $cliente->razon_social ?: $cliente->nombre,
                ], $cajero);
            }

            if ($modalidad === 'CREDITO') {
                CuentaCorrienteMov::create([
                    'cliente_id' => $cliente->id, 'tipo' => 'CARGO', 'guia_id' => $guia->id, 'importe' => $guia->importe_total,
                    'vence_en' => now()->addDays((int) $cliente->dias_credito)->toDateString(),
                    'descripcion' => "Guía {$guia->numero}", 'created_by' => $cajero->id,
                    'fecha' => now(), // desde la app, igual que el resto: el corte mensual filtra por esta fecha
                ]);
            }

            return ['guia' => $guia->fresh(['piezas', 'cargos']), 'pago' => $pago, 'cambio' => $cambio, 'cotizacion' => $cotizacion, 'factura' => $factura];
        });
    }

    private function exigirCobro(?array $cobro, float $importe): void
    {
        if (! $cobro || empty($cobro['medio'])) {
            throw ValidationException::withMessages(['cobro.medio' => 'Indicá cómo paga: efectivo o QR.']);
        }
        if ($cobro['medio'] === 'EFECTIVO' && (float) ($cobro['recibido'] ?? 0) < $importe) {
            throw ValidationException::withMessages(['cobro.recibido' => 'Lo recibido (Bs '.number_format((float) ($cobro['recibido'] ?? 0), 2, ',', '.').') no alcanza para el total de Bs '.number_format($importe, 2, ',', '.').'.']);
        }
    }

    private function exigirCredito(Cliente $cliente, float $total): void
    {
        if ($cliente->modalidad_pago !== 'CREDITO') {
            throw ValidationException::withMessages(['modalidad_pago' => "{$cliente->nombre} no tiene crédito habilitado."]);
        }
        $saldo = (float) CuentaCorrienteMov::where('cliente_id', $cliente->id)->sum('importe');
        $disponible = (float) $cliente->limite_credito - $saldo;
        if ($total > $disponible) {
            throw ValidationException::withMessages(['modalidad_pago' => 'El envío (Bs '.number_format($total, 2, ',', '.').') supera el crédito disponible (Bs '.number_format(max(0, $disponible), 2, ',', '.').').']);
        }
    }

    /** Punto de entrega en EWKT (lo entiende el cast a geography de la base), si vienen lat/lng. */
    private function punto(array $d): ?string
    {
        return isset($d['destinatario']['lat'], $d['destinatario']['lng'])
            ? sprintf('SRID=4326;POINT(%F %F)', (float) $d['destinatario']['lng'], (float) $d['destinatario']['lat'])
            : null;
    }

    /** Retira en sucursal → la ciudad de esa sucursal; si no, la ciudad indicada. */
    private function ciudadDestinoId(array $d): int
    {
        if (! empty($d['retira_en_sucursal_id'])) {
            return (int) Branch::whereKey($d['retira_en_sucursal_id'])->value('ciudad_id');
        }

        return (int) $d['ciudad_destino_id'];
    }
}
