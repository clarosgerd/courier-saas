<?php

namespace App\Actions;

use App\Events\GuiaCreated;
use App\Jobs\GenerateGuiaLabel;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\GuiaSeguro;
use App\Models\Pieza;
use App\Support\Envios\ReglasTransporte;
use App\Support\Guias\ResuelveUbicacionGuia;
use App\Support\Log\RedTramos;
use App\Support\Seguros\SeguroResolver;
use App\Support\Tarifas\TarifaResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reemplaza CreateShipmentAction (T18). Crea la guía + sus piezas: `piezas` (lista, 1..MAX_PIEZAS) o,
 * para los canales de siempre, una sola armada con weight_kg/length_cm/width_cm/height_cm. Cada pieza
 * lleva su código EMP-GUIA-n/total y su etiqueta. El peso/medidas viven en la pieza, no en la guía,
 * así que la tarifa se calcula DESPUÉS de crear las piezas (TarifaResolver suma el peso tarifable de
 * cada una vía `fn_peso_tarifable`).
 */
class CreateGuiaAction
{
    public const MAX_PIEZAS = 99;

    public function __construct(
        private ResuelveUbicacionGuia $ubicacion = new ResuelveUbicacionGuia,
        private TarifaResolver $tarifas = new TarifaResolver,
        private SeguroResolver $seguros = new SeguroResolver,
    ) {}

    /**
     * @param  array{
     *     sender_name: string, sender_phone: string, sender_address: string,
     *     cliente_id?: ?int, merchant_user_id?: ?int,
     *     recipient_name: string, recipient_phone: string, recipient_address: string,
     *     origin_city: string, destination_city: string,
     *     weight_kg?: ?float, length_cm?: ?float, width_cm?: ?float, height_cm?: ?float,
     *     piezas?: list<array{peso_kg?: ?float, largo_cm?: ?float, ancho_cm?: ?float, alto_cm?: ?float, descripcion?: ?string, tipo_embalaje?: ?string}>,
     *     payment_type?: string, cod_amount?: float, courier_id?: ?int, branch_id?: ?int,
     *     canal?: string, external_platform?: ?string, external_order_id?: ?string, servicio_id?: ?int,
     *     seguro?: array{
     *         categoria: string, valor_asegurado: float, contenido: string,
     *         aseguradora?: ?string, nro_certificado?: ?string,
     *         items?: list<array{articulo: string, marca?: ?string, modelo: string, serie_imei: string, estado: string, cantidad?: int, valor_unitario: float}>,
     *     },
     *     direccion_recojo_id?: ?int, recojo_ventana_desde?: ?string, recojo_ventana_hasta?: ?string,
     * } $data
     */
    public function handle(array $data): Guia
    {
        $cliente = $this->resolverCliente($data);
        // StageADMIN · ADM-10: un cliente bloqueado (bloqueo manual, ej. deuda vencida), rechazado o
        // inactivo no genera envíos nuevos. PENDIENTE todavía pasa: cortarlo cambiaría flujos de
        // comercios/mostrador que hoy funcionan, queda como decisión de negocio aparte.
        if (in_array($cliente->estado, ['BLOQUEADO', 'RECHAZADO', 'INACTIVO'], true)) {
            throw ValidationException::withMessages(['cliente_id' => match ($cliente->estado) {
                'BLOQUEADO' => "El cliente {$cliente->nombre} está bloqueado: no puede generar envíos hasta que lo desbloqueen.",
                'RECHAZADO' => "La solicitud de alta de {$cliente->nombre} fue rechazada.",
                default => "El cliente {$cliente->nombre} está inactivo.",
            }]);
        }
        $canal = $data['canal'] ?? 'WEB';
        $sucursalId = $data['branch_id'] ?? $this->ubicacion->sucursalPorDefectoId();

        // Mostrador (ADM-20) la manda explícita (PREPAGO/COLLECT/COD/CREDITO); el resto de los
        // canales sigue derivándola de payment_type + cod_amount como siempre.
        $modalidadPago = $data['modalidad_pago']
            ?? (($data['payment_type'] ?? 'cod') === 'cod' && ($data['cod_amount'] ?? 0) > 0 ? 'COD' : 'PREPAGO');
        $sucursalRetiroId = $data['sucursal_retiro_id'] ?? null;
        $piezas = self::piezasDe($data);
        $pesos = array_filter(array_column($piezas, 'peso_kg'), fn ($p) => $p !== null);

        $guia = Guia::create([
            'cliente_id' => $cliente->id,
            'canal' => $canal,
            // MOSTRADOR: el cliente trae el paquete, ya está en la sucursal (REC). `recogida`: el
            // mensajero la registra en el recojo con el paquete en la mano (REC).
            // Cualquier otro canal: todavía no hay nadie físicamente con el paquete (PRE).
            'estado' => $canal === 'MOSTRADOR' || ! empty($data['recogida']) ? 'REC' : 'PRE',
            // MSG-14: número dado por el celular sin conexión (ya validado contra su rango); si no, se reserva.
            'numero' => $data['numero'] ?? null,
            'remitente' => [
                'nombre' => $data['sender_name'], 'telefono' => $data['sender_phone'], 'direccion' => $data['sender_address'],
            ],
            'destinatario' => array_filter([
                'nombre' => $data['recipient_name'], 'telefono' => $data['recipient_phone'], 'direccion' => $data['recipient_address'],
                // Mostrador: el CI del destinatario, para verificar a quién se entrega un envío asegurado (ADM-21).
                'documento' => $data['recipient_doc'] ?? null,
            ], fn ($v) => $v !== null),
            'sucursal_origen_id' => $sucursalId,
            // "Retira en sucursal": la guía va a esa sucursal; si no, sigue el valor de siempre.
            'sucursal_destino_id' => $sucursalRetiroId ?? $this->sucursalDestino($sucursalId, $data['destination_city'] ?? null),
            'sucursal_retiro_id' => $sucursalRetiroId,
            'contacto_destino_id' => $data['contacto_destino_id'] ?? null,
            // Dónde se entrega: la dirección registrada y/o el punto [lng, lat]. La zona de reparto la
            // completa el trigger `tg_guia_zona` (recargo "zona extendida", ruteo).
            'direccion_entrega_id' => $data['direccion_entrega_id'] ?? null,
            'punto_entrega' => isset($data['punto_entrega']) ? sprintf('SRID=4326;POINT(%F %F)', $data['punto_entrega'][0], $data['punto_entrega'][1]) : null,
            'ciudad_origen_id' => $this->ubicacion->ciudadId($data['origin_city'] ?? null, 'guia nueva: origin_city'),
            'ciudad_destino_id' => $this->ubicacion->ciudadId($data['destination_city'] ?? null, 'guia nueva: destination_city'),
            'total_piezas' => count($piezas),
            'peso_real_kg' => $pesos ? round(array_sum($pesos), 2) : null,
            'modalidad_pago' => $modalidadPago,
            'monto_cod' => $modalidadPago === 'COD' ? $data['cod_amount'] : 0,
            'courier_id' => $data['courier_id'] ?? null,
            'external_platform' => $data['external_platform'] ?? null,
            'external_order_id' => $data['external_order_id'] ?? null,
            'servicio_id' => $data['servicio_id'] ?? null,
            'direccion_recojo_id' => $data['direccion_recojo_id'] ?? null,
            // StageCLI (pre-guía del cliente): quién la armó, ventana de entrega pedida, cómo paga y datos
            // para el mensajero y la factura.
            ...collect($data)->only([
                'cliente_usuario_id', 'ventana_desde', 'ventana_hasta', 'permite_cambios_destinatario', 'fecha_estimada',
                'descripcion', 'medio_pago_previsto', 'imprime_mensajero', 'nota_recojo', 'factura_datos', 'guia_original_id', 'es_retorno',
                // StageAIR: AWB (numeración AWB con el prefijo de la empresa), tipo de carga e instrucciones de manejo.
                'tipo', 'awb_prefijo', 'tipo_carga', 'instrucciones_manejo',
            ])->filter(fn ($v) => $v !== null)->all(),
        ]);

        foreach ($piezas as $i => $pieza) {
            ReglasTransporte::crearPieza(['guia_id' => $guia->id, 'nro_pieza' => $i + 1, 'estado' => $guia->estado, ...$pieza]);
        }

        $calculo = $this->tarifas->resolve($guia->fresh(['piezas', 'cliente', 'servicio', 'sucursalOrigen']));
        $guia->update([
            'importe_flete' => $calculo['flete'],
            'importe_recargos' => $calculo['recargos'],
            'importe_total' => round($calculo['flete'] + $calculo['recargos'], 2),
            'peso_volumetrico_kg' => $calculo['peso_volumetrico_kg'],
            'peso_tarifable_kg' => $calculo['peso_tarifable_kg'],
        ]);

        if ($calculo['flete'] > 0) {
            $guia->cargos()->create(['concepto' => 'FLETE', 'importe' => $calculo['flete']]);
        }
        foreach ($calculo['detalle_recargos'] as $recargo) {
            $guia->cargos()->create(['concepto' => $recargo['concepto'], 'importe' => $recargo['importe']]);
        }

        if (! empty($data['seguro'])) {
            $this->asegurar($guia, $data['seguro']);
        }

        // Toda lectura y evento es por pieza (principio de diseño #1): uno por cada una.
        foreach ($guia->piezas()->orderBy('nro_pieza')->pluck('id') as $piezaId) {
            $guia->eventos()->create([
                'pieza_id' => $piezaId,
                'estado' => $guia->estado,
                'ocurrido_en' => now(),
                'user_id' => Auth::id(),
                'descripcion' => 'Guía creada',
            ]);
        }

        if (! empty($data['direccion_recojo_id'])) {
            $this->confirmarPreguia($guia, $data);
        }

        // LOG-11: plan de tramos por la red de hubs (ETA por tramo) y código de ruteo de la etiqueta.
        app(RedTramos::class)->planificarGuia($guia->fresh());

        GuiaCreated::dispatch($guia);
        GenerateGuiaLabel::dispatch($guia);

        return $guia->fresh();
    }

    /**
     * Sucursal de destino: la de la ciudad destino si es otra ciudad (la oficina primero); si no hay
     * sucursal ahí, o es la misma ciudad, la de origen (la entrega sale de ahí).
     */
    private function sucursalDestino(?int $origenId, ?string $ciudadDestino): ?int
    {
        // Solo si la ciudad calza con el catálogo (sin el resguardo de "la primera ciudad").
        $ciudadId = $ciudadDestino ? DB::table('ciudad')->whereRaw('lower(nombre) = lower(?)', [$ciudadDestino])->value('id') : null;
        if (! $ciudadId || ! $origenId || DB::table('branches')->where('id', $origenId)->value('ciudad_id') === $ciudadId) {
            return $origenId;
        }

        return DB::table('branches')->where('ciudad_id', $ciudadId)->where('activa', true)
            ->orderByRaw("tipo = 'OFICINA' desc")->orderBy('id')->value('id') ?? $origenId;
    }

    /**
     * Seguro opcional (sección 8 del .sql). La prima se calcula server-side
     * (`SeguroResolver`, nunca se confía en una que venga del cliente);
     * `guia`/`guia_seguro`/`guia_seguro_item` van en una sola transacción
     * porque `tg_seguro_electronico`/`tg_seguro_electronico_item` (fase 3)
     * son CONSTRAINT TRIGGERS DEFERRABLE INITIALLY DEFERRED sobre
     * `guia_seguro`/`guia_seguro_item`: si el insert de `guia_seguro` fuera
     * su propia transacción implícita, el trigger validaría la suma de
     * `guia_seguro_item` ANTES de que los items existieran. `tg_guia_valida_seguro`
     * (sobre `guia`, inmediato) rechaza con una excepción real de Postgres si
     * el `servicio` de la guía no admite seguro -- no se duplica esa regla en
     * PHP, la BD es la fuente de verdad (mismo criterio que el resto del
     * dominio STAGE-CARGO).
     */
    private function asegurar(Guia $guia, array $seguro): void
    {
        $calculo = $this->seguros->calcularPrima($seguro['categoria'], (float) $seguro['valor_asegurado']);

        DB::transaction(function () use ($guia, $seguro, $calculo) {
            $guia->update([
                'asegurado' => true,
                'valor_declarado' => $seguro['valor_asegurado'],
                'importe_seguro' => $calculo['prima'],
                'importe_total' => round($guia->importe_flete + $guia->importe_recargos + $calculo['prima'], 2),
            ]);

            $guiaSeguro = GuiaSeguro::create([
                'guia_id' => $guia->id,
                'categoria' => $seguro['categoria'],
                'aseguradora' => $seguro['aseguradora'] ?? $calculo['aseguradora'],
                'nro_certificado' => $seguro['nro_certificado'] ?? null,
                'valor_asegurado' => $seguro['valor_asegurado'],
                'tasa' => $calculo['tasa'],
                'prima' => $calculo['prima'],
                'contenido' => $seguro['contenido'],
            ]);

            foreach ($seguro['items'] ?? [] as $item) {
                $guiaSeguro->items()->create($item);
            }
        });

        $guia->cargos()->create(['concepto' => 'SEGURO', 'importe' => $calculo['prima']]);
    }

    /**
     * `fn_confirmar_preguia()` real de Postgres (fase 5) -- junta la guía a
     * una `solicitud_recojo` existente que cubra la ventana pedida, o crea
     * una nueva, y pasa la guía a RAS. No tiene sentido si `canal=MOSTRADOR`
     * (el cliente ya trajo el paquete, `estado` arranca en REC, no PRE) --
     * no se duplica esa validación en PHP, se deja que la función la
     * rechace igual que `tg_guia_valida_seguro` en `asegurar()`.
     *
     * La función hace `UPDATE guia SET estado = 'RAS' ...` por su cuenta
     * (no pasa por Eloquent) e inserta su propio `evento_tracking` --
     * `$guia->refresh()` es obligatorio después de llamarla, mismo motivo
     * documentado en `SolicitudCambioEntrega` (fase 8): nada que escriba la
     * BD por su cuenta, sea trigger o función, se refleja solo en el objeto
     * en memoria.
     */
    private function confirmarPreguia(Guia $guia, array $data): void
    {
        $guia->confirmarPreguia(
            Carbon::parse($data['recojo_ventana_desde']),
            Carbon::parse($data['recojo_ventana_hasta']),
        );
        $guia->refresh();
    }

    /**
     * Las piezas del envío: `piezas` si viene, si no una sola con weight_kg/length_cm/... (canales
     * que todavía mandan un único bulto).
     *
     * @return list<array{peso_kg: ?float, largo_cm: ?float, ancho_cm: ?float, alto_cm: ?float, descripcion?: ?string, tipo_embalaje?: ?string}>
     */
    public static function piezasDe(array $data): array
    {
        $piezas = ! empty($data['piezas']) ? array_values($data['piezas']) : [[
            'peso_kg' => $data['weight_kg'] ?? null, 'largo_cm' => $data['length_cm'] ?? null,
            'ancho_cm' => $data['width_cm'] ?? null, 'alto_cm' => $data['height_cm'] ?? null,
        ]];
        if (count($piezas) > self::MAX_PIEZAS) {
            throw ValidationException::withMessages(['piezas' => 'Una guía admite hasta '.self::MAX_PIEZAS.' piezas.']);
        }

        return array_map(fn (array $p) => array_filter([
            'peso_kg' => $p['peso_kg'] ?? null, 'largo_cm' => $p['largo_cm'] ?? null,
            'ancho_cm' => $p['ancho_cm'] ?? null, 'alto_cm' => $p['alto_cm'] ?? null,
            'descripcion' => $p['descripcion'] ?? null, 'tipo_embalaje' => $p['tipo_embalaje'] ?? null,
            // Interlínea (StageAIR): la saca del courier conserva el código de su etiqueta.
            'codigo' => $p['codigo_interlinea'] ?? null,
            // Modelo v14: tipo de envío, categoría de contenido y artículo restringido (reglas en `fn_pieza_valida_modo`).
            'tipo_envio' => isset($p['tipo_envio']) ? strtoupper($p['tipo_envio']) : null,
            'categoria' => isset($p['categoria']) ? strtoupper($p['categoria']) : null,
            'tipo_carga' => isset($p['tipo_carga']) ? strtoupper($p['tipo_carga']) : null,
        ], fn ($v, $k) => $v !== null || in_array($k, ['peso_kg', 'largo_cm', 'ancho_cm', 'alto_cm'], true), ARRAY_FILTER_USE_BOTH), $piezas);
    }

    private function resolverCliente(array $data): Cliente
    {
        if (! empty($data['cliente_id'])) {
            return Cliente::findOrFail($data['cliente_id']);
        }

        if (! empty($data['merchant_user_id'])) {
            return Cliente::firstOrCreate(
                ['user_id' => $data['merchant_user_id']],
                ['tipo_persona' => 'CORPORATIVO', 'nombre' => $data['sender_name'], 'razon_social' => $data['sender_name'], 'canal_alta' => 'ADMIN'],
            );
        }

        // Ventanilla u otro canal sin comercio ni cliente explícito: igual
        // resguardo que la migración de datos de la fase 2 -- busca por
        // celular antes de crear uno nuevo, para no duplicar al mismo
        // remitente en cada guía que trae a mostrador.
        return Cliente::firstOrCreate(
            ['celular' => $data['sender_phone']],
            ['tipo_persona' => 'NATURAL', 'nombre' => $data['sender_name'], 'canal_alta' => $data['canal'] ?? 'MOSTRADOR'],
        );
    }
}
