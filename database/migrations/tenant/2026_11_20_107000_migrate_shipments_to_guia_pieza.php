<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Fase 2 -- migra cada `shipments` existente a 1 `guia` + 1 `pieza`, y cada
 * `shipment_events` suyo a `evento_tracking`. NO se toca `shipments` ni se
 * borra nada (Shipment/ShipmentController/RateResolver siguen funcionando
 * igual que hoy) -- esta fase construye y puebla el esquema nuevo en
 * paralelo; cortar la API para que escriba en `guia`/`pieza` en vez de
 * `shipments` es la fase 2b (todavía no hecha, ver brain doc).
 *
 * Mapeos reales encontrados verificando contra la BD de la demo:
 * - `shipments.merchant_id` NULL (el envío real `GU-DEMO-HIST1` lo tiene así,
 *   aunque su `sender_name` coincide con el comercio real de la fase 1) ->
 *   se busca un `cliente` existente por celular (`sender_phone`); si no
 *   existe, se crea uno NATURAL con canal_alta=MOSTRADOR (snapshot del
 *   remitente del envío, igual que el .sql trata un envío de mostrador).
 * - `origin_city`/`destination_city` son texto libre, no siempre van a
 *   matchear alguna de las 9 ciudades sembradas en la fase 1 -- si no hay
 *   match exacto (case-insensitive), se usa la primera ciudad activa del
 *   tenant como resguardo y se deja un Log::warning (no se puede dejar
 *   `ciudad_origen_id`/`ciudad_destino_id` en NULL, son NOT NULL en `guia`).
 * - `branch_id` (si existe) se usa como sucursal de origen Y destino -- el
 *   modelo actual no distingue las dos; si no hay `branch_id`, se usa la
 *   primera sucursal activa del tenant.
 */
return new class extends Migration
{
    private const MAPA_ESTADO = [
        'pending' => 'RAS',
        'picked_up' => 'REC',
        'in_transit' => 'RUT',
        'delivered' => 'ENT',
        'failed' => 'NEN',
        'cancelled' => 'ANU',
    ];

    public function up(): void
    {
        if (DB::table('shipments')->count() === 0) {
            return;
        }

        $sigla = tenant()?->siglaOperativa() ?? 'EMP';

        // Caso real encontrado probando esta migración en un tenant sin ninguna
        // sucursal todavía creada -- guia.sucursal_origen_id/destino_id son
        // NOT NULL, así que sin esto la migración revienta en vez de migrar.
        $sucursalFallbackId = DB::table('branches')->orderBy('id')->value('id')
            ?? DB::table('branches')->insertGetId(['name' => 'Sucursal Principal', 'tipo' => 'OFICINA', 'city' => 'N/D', 'address' => 'N/D', 'created_at' => now(), 'updated_at' => now()]);
        $ciudadFallbackId = DB::table('ciudad')->orderBy('id')->value('id');

        foreach (DB::table('shipments')->orderBy('id')->get() as $shipment) {
            $clienteId = $this->resolverCliente($shipment);
            $sucursalId = $shipment->branch_id ?? $sucursalFallbackId;
            $ciudadOrigenId = $this->resolverCiudad($shipment->origin_city, $ciudadFallbackId, $shipment->tracking_number, 'origin_city');
            $ciudadDestinoId = $this->resolverCiudad($shipment->destination_city, $ciudadFallbackId, $shipment->tracking_number, 'destination_city');

            $numero = $shipment->id;
            $estado = self::MAPA_ESTADO[$shipment->status] ?? 'RAS';
            // Bug real encontrado con un shipment payment_type=cod pero
            // cod_amount=0 (nunca se llegó a configurar un monto a cobrar) --
            // guia.modalidad_pago=COD exige monto_cod > 0 (guia_cod_check), así
            // que acá "cod sin monto" se trata como PREPAGO, no como COD.
            $modalidadPago = ($shipment->payment_type === 'cod' && $shipment->cod_amount > 0) ? 'COD' : 'PREPAGO';

            $guiaId = (string) Str::uuid();

            DB::table('guia')->insert([
                'id' => $guiaId,
                'numero' => $numero,
                'digito_verif' => $numero % 7,
                'tipo' => 'COURRIER',
                'canal' => $shipment->external_platform ? 'API' : 'MOSTRADOR',
                'estado' => $estado,
                'cliente_id' => $clienteId,
                'remitente' => json_encode([
                    'nombre' => $shipment->sender_name, 'telefono' => $shipment->sender_phone, 'direccion' => $shipment->sender_address,
                ]),
                'destinatario' => json_encode([
                    'nombre' => $shipment->recipient_name, 'telefono' => $shipment->recipient_phone, 'direccion' => $shipment->recipient_address,
                ]),
                'punto_entrega' => $shipment->destination_point,
                'sucursal_origen_id' => $sucursalId,
                'sucursal_destino_id' => $sucursalId,
                'ciudad_origen_id' => $ciudadOrigenId,
                'ciudad_destino_id' => $ciudadDestinoId,
                'total_piezas' => 1,
                'peso_real_kg' => $shipment->weight_kg,
                'modalidad_pago' => $modalidadPago,
                'importe_flete' => $shipment->shipping_fee,
                'importe_total' => $shipment->shipping_fee,
                'monto_cod' => $shipment->cod_amount,
                'tarifa_confirmada' => true,
                'entregada_en' => $shipment->delivered_at,
                'created_at' => $shipment->created_at,
                'updated_at' => $shipment->updated_at,
            ]);

            $piezaId = (string) Str::uuid();

            DB::table('pieza')->insert([
                'id' => $piezaId,
                'guia_id' => $guiaId,
                'nro_pieza' => 1,
                'codigo' => "{$sigla}-".str_pad((string) $numero, 8, '0', STR_PAD_LEFT).'-1/1',
                'descripcion' => null,
                'peso_kg' => $shipment->weight_kg,
                'largo_cm' => $shipment->length_cm,
                'ancho_cm' => $shipment->width_cm,
                'alto_cm' => $shipment->height_cm,
                'estado' => $estado,
                'etiqueta_impresa' => $shipment->label_generated_at !== null,
                'created_at' => $shipment->created_at,
                'updated_at' => $shipment->updated_at,
            ]);

            foreach (DB::table('shipment_events')->where('shipment_id', $shipment->id)->orderBy('id')->get() as $event) {
                $referencia = array_filter([
                    'pod_photo_url' => $event->pod_photo_url ?? null,
                    'signature_url' => $event->signature_url ?? null,
                ]);

                DB::table('evento_tracking')->insert([
                    'id' => (string) Str::uuid(),
                    'pieza_id' => $piezaId,
                    'guia_id' => $guiaId,
                    'estado' => self::MAPA_ESTADO[$event->status] ?? 'RAS',
                    'ocurrido_en' => $event->created_at,
                    'registrado_en' => $event->created_at,
                    'user_id' => $event->caused_by_user_id,
                    'punto' => ($event->lat && $event->lng) ? DB::raw("ST_GeogFromText('POINT({$event->lng} {$event->lat})')") : null,
                    'referencia' => $referencia ? json_encode($referencia) : null,
                    'descripcion' => $event->note,
                ]);
            }
        }
    }

    private function resolverCliente(object $shipment): int
    {
        if ($shipment->merchant_id) {
            $clienteId = DB::table('cliente')->where('user_id', $shipment->merchant_id)->value('id');
            if ($clienteId) {
                return $clienteId;
            }
        }

        $clienteId = DB::table('cliente')->where('celular', $shipment->sender_phone)->value('id');
        if ($clienteId) {
            return $clienteId;
        }

        return DB::table('cliente')->insertGetId([
            'tipo_persona' => 'NATURAL',
            'nombre' => $shipment->sender_name,
            'celular' => $shipment->sender_phone,
            'estado' => 'ACTIVO',
            'canal_alta' => 'MOSTRADOR',
            'aprobado_en' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function resolverCiudad(?string $nombre, ?int $fallbackId, string $referencia, string $campo): ?int
    {
        if ($nombre) {
            $ciudadId = DB::table('ciudad')->whereRaw('lower(nombre) = lower(?)', [$nombre])->value('id');
            if ($ciudadId) {
                return $ciudadId;
            }
        }

        Log::warning("Migración shipments->guia: {$campo} '{$nombre}' de {$referencia} no coincide con ninguna ciudad sembrada, se usa el resguardo");

        return $fallbackId;
    }

    public function down(): void
    {
        // No se revierte: borrar guia/pieza/evento_tracking acá borraría TODO lo
        // que se haya creado en esos 3 días (fase 2b en adelante), no solo lo
        // migrado por este archivo. Si hace falta deshacer, usar un backup real.
    }
};
