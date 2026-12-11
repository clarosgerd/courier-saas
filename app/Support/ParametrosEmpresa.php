<?php

namespace App\Support;

use App\Models\Parametro;

/**
 * ADM-02 -- catálogo de los parámetros de la empresa guardados en `parametro` (BD del tenant).
 * Solo se aceptan las claves de acá; lo que no se guardó todavía devuelve su default, así una
 * empresa recién aprobada ya tiene valores razonables sin sembrar nada.
 *
 * Agrupados como las pestañas de la especificación: `datos` (lo fiscal; nombre/logo/color viven
 * en el tenant central), `operacion` y `clientes`.
 */
class ParametrosEmpresa
{
    /** @var array<string, array<string, array{default: mixed, reglas: array, descripcion: string}>> */
    public const CATALOGO = [
        'datos' => [
            'razon_social' => ['default' => null, 'reglas' => ['nullable', 'string', 'max:200'], 'descripcion' => 'Razón social para facturación.'],
            'nit' => ['default' => null, 'reglas' => ['nullable', 'string', 'max:20'], 'descripcion' => 'NIT de la empresa.'],
            'direccion' => ['default' => null, 'reglas' => ['nullable', 'string', 'max:255'], 'descripcion' => 'Dirección de la casa matriz.'],
            'telefono' => ['default' => null, 'reglas' => ['nullable', 'string', 'max:20'], 'descripcion' => 'Teléfono de contacto.'],
            'email' => ['default' => null, 'reglas' => ['nullable', 'email', 'max:150'], 'descripcion' => 'Correo de contacto.'],
        ],
        'operacion' => [
            'hora_corte_recojos' => ['default' => '17:00', 'reglas' => ['required', 'date_format:H:i'], 'descripcion' => 'Hasta qué hora se aceptan recojos para el mismo día.'],
            'hora_corte_autogestion' => ['default' => '20:00', 'reglas' => ['required', 'date_format:H:i'], 'descripcion' => 'Hasta qué hora el destinatario puede cambiar la entrega del día siguiente.'],
            'intentos_max_entrega' => ['default' => 3, 'reglas' => ['required', 'integer', 'min:1', 'max:10'], 'descripcion' => 'Intentos de entrega antes de devolver al remitente.'],
            'radio_pod_metros' => ['default' => 150, 'reglas' => ['required', 'integer', 'min:10', 'max:5000'], 'descripcion' => 'Distancia máxima entre el POD y la dirección de entrega.'],
            'dias_custodia' => ['default' => 30, 'reglas' => ['required', 'integer', 'min:1', 'max:365'], 'descripcion' => 'Días que se guarda un envío no retirado.'],
            // StageLOG · LOG-14: cargo por almacenaje de lo que está en custodia.
            'custodia_dias_gratis' => ['default' => 3, 'reglas' => ['required', 'integer', 'min:0', 'max:365'], 'descripcion' => 'Días en custodia sin cargo por almacenaje.'],
            'custodia_cargo_diario' => ['default' => 5, 'reglas' => ['required', 'numeric', 'min:0', 'max:10000'], 'descripcion' => 'Cargo por almacenaje por día en custodia (Bs), después de los días gratis.'],
            'limite_recojos_por_mensajero' => ['default' => 10, 'reglas' => ['required', 'integer', 'min:1', 'max:100'], 'descripcion' => 'Recojos simultáneos que puede tomar un mensajero.'],
            'radio_bolsa_recojos_metros' => ['default' => 3000, 'reglas' => ['required', 'integer', 'min:100', 'max:50000'], 'descripcion' => 'Radio en que un mensajero ve recojos disponibles.'],
            // StageLOG · LOG-04: optimizador de rutas de entrega.
            'hora_inicio_reparto' => ['default' => '09:00', 'reglas' => ['required', 'date_format:H:i'], 'descripcion' => 'Hora a la que salen las rutas de entrega (ETA de la primera parada).'],
            'velocidad_reparto_kmh' => ['default' => 20, 'reglas' => ['required', 'numeric', 'min:5', 'max:80'], 'descripcion' => 'Velocidad media en la ciudad para estimar las rutas de entrega.'],
            'minutos_por_parada' => ['default' => 6, 'reglas' => ['required', 'integer', 'min:1', 'max:60'], 'descripcion' => 'Minutos que se calculan por cada entrega.'],
            // ADM-04: con true, la app del mensajero solo opera desde un celular aprobado (header X-Dispositivo).
            // Por defecto, encendido (STAGEADMIN_EXIGIR_DISPOSITIVO); las empresas que ya operaban sin
            // celulares registrados quedaron en false (migración `exigir_dispositivo_en_empresas_existentes`).
            'exigir_dispositivo' => ['default' => true, 'default_config' => 'services.dispositivos.exigir_por_defecto', 'reglas' => ['required', 'boolean'], 'descripcion' => 'Los mensajeros solo operan desde un celular registrado y aprobado.'],
        ],
        // ADM-06 F2: alertas de flota.
        'flota' => [
            'dias_aviso_documentos' => ['default' => 30, 'reglas' => ['required', 'integer', 'min:1', 'max:180'], 'descripcion' => 'Con cuántos días de anticipación se avisa que vence un documento del vehículo.'],
            'km_aviso_mantenimiento' => ['default' => 500, 'reglas' => ['required', 'integer', 'min:0', 'max:10000'], 'descripcion' => 'Cuántos km antes del próximo mantenimiento se avisa.'],
            'aviso_diario' => ['default' => true, 'reglas' => ['required', 'boolean'], 'descripcion' => 'Mandar cada mañana por correo las alertas de la flota a quienes la gestionan.'],
        ],
        // ADM-27: alerta de stickers prenumerados.
        'etiquetas' => [
            'rollos_minimos_almacen' => ['default' => 2, 'reglas' => ['required', 'integer', 'min:0', 'max:1000'], 'descripcion' => 'Con cuántos rollos de stickers en almacén (o menos) se avisa que hay que hacer un pedido nuevo.'],
        ],
        // Modo simplificado (sección 6.20): muestra aleatoria al recibir y escalamiento por diferencias.
        'simplificado' => [
            'muestra_pct' => ['default' => 10, 'reglas' => ['required', 'integer', 'min:1', 'max:100'], 'descripcion' => 'Porcentaje de piezas de la muestra aleatoria al recibir un despacho.'],
            'muestra_min' => ['default' => 3, 'reglas' => ['required', 'integer', 'min:1', 'max:100'], 'descripcion' => 'Mínimo de piezas de la muestra aleatoria.'],
            'max_diferencias_30d' => ['default' => 2, 'reglas' => ['required', 'integer', 'min:0', 'max:100'], 'descripcion' => 'Diferencias de conteo o muestras fallidas en 30 días que se toleran antes de exigir recepción física.'],
            'dias_fisica_obligatoria' => ['default' => 30, 'reglas' => ['required', 'integer', 'min:1', 'max:365'], 'descripcion' => 'Días de recepción física obligatoria cuando una sucursal supera el máximo de diferencias.'],
        ],
        // ADM-14: comisión que la empresa descuenta al rendir lo cobrado contra entrega.
        'cod' => [
            'comision_pct' => ['default' => 0, 'reglas' => ['required', 'numeric', 'min:0', 'max:100'], 'descripcion' => 'Comisión sobre lo cobrado contra entrega (%).'],
            'comision_minima' => ['default' => 0, 'reglas' => ['required', 'numeric', 'min:0', 'max:99999'], 'descripcion' => 'Comisión mínima por guía (Bs).'],
        ],
        // StageBOX: dirección del warehouse de Miami, numeración del casillero y urgencia de los sin identificar.
        'box' => [
            'direccion_warehouse' => ['default' => '8400 NW 25th St, Doral, FL 33122, USA', 'reglas' => ['required', 'string', 'max:255'], 'descripcion' => 'Dirección del warehouse de Miami que el cliente usa al comprar (va con su nombre y su código BOX).'],
            'telefono_warehouse' => ['default' => null, 'reglas' => ['nullable', 'string', 'max:30'], 'descripcion' => 'Teléfono del warehouse para la dirección de compra.'],
            'dias_urgente_sin_identificar' => ['default' => 7, 'reglas' => ['required', 'integer', 'min:1', 'max:90'], 'descripcion' => 'Días en el warehouse sin identificar a partir de los que un paquete es urgente.'],
            'numero_inicial_casillero' => ['default' => 1000, 'reglas' => ['required', 'integer', 'min:1', 'max:999999'], 'descripcion' => 'Número del primer casillero (BOX1000).'],
            'prefijo_casillero' => ['default' => 'BOX', 'reglas' => ['required', 'regex:/^[A-Z]{2,5}$/'], 'descripcion' => 'Prefijo del código de casillero (BOX1234).'],
        ],
        // StageAIR: prefijo de las AWB de la empresa y almacenaje en el aeropuerto de destino.
        'aereo' => [
            'awb_prefijo' => ['default' => '930', 'reglas' => ['required', 'regex:/^\d{3}$/'], 'descripcion' => 'Prefijo de 3 dígitos de las AWB (930-12345675).'],
            'almacenaje_dias_gratis' => ['default' => 2, 'reglas' => ['required', 'integer', 'min:0', 'max:60'], 'descripcion' => 'Días en el aeropuerto de destino sin cargo por almacenaje.'],
            'almacenaje_cargo_kg_dia' => ['default' => 0.5, 'reglas' => ['required', 'numeric', 'min:0', 'max:1000'], 'descripcion' => 'Almacenaje en el aeropuerto: Bs por kg tarifable por día, después de los días gratis.'],
            'cierre_carga_minutos' => ['default' => 120, 'reglas' => ['required', 'integer', 'min:0', 'max:1440'], 'descripcion' => 'Cierre de carga por defecto de un vuelo: minutos antes de la salida.'],
        ],
        // Facturación con ERPbo: códigos SIN por defecto (cada concepto o servicio puede usar otros,
        // ver `facturacion_concepto`) y la sucursal/punto de venta del SIN para lo que no es de una
        // sucursal (corte mensual, venta de cupones). Los códigos salen de los catálogos de ERPbo.
        'facturacion' => [
            'actividad' => ['default' => null, 'reglas' => ['nullable', 'regex:/^\d{4,10}$/'], 'descripcion' => 'Actividad económica del SIN con la que factura la empresa.'],
            'codigo_producto_sin' => ['default' => null, 'reglas' => ['nullable', 'integer', 'min:1'], 'descripcion' => 'Código de producto/servicio del SIN por defecto.'],
            'unidad_medida' => ['default' => 58, 'reglas' => ['required', 'integer', 'min:1'], 'descripcion' => 'Unidad de medida del SIN (58 = unidad de servicios).'],
            'sucursal_matriz' => ['default' => 0, 'reglas' => ['required', 'integer', 'min:0', 'max:9999'], 'descripcion' => 'Código de sucursal del SIN para lo facturado sin sucursal (0 = casa matriz).'],
            'punto_venta_matriz' => ['default' => 0, 'reglas' => ['required', 'integer', 'min:0', 'max:9999'], 'descripcion' => 'Punto de venta del SIN para lo facturado sin sucursal.'],
        ],
        'clientes' => [
            'alta_persona' => ['default' => 'automatica', 'reglas' => ['required', 'in:automatica,aprobacion'], 'descripcion' => 'Alta de clientes persona desde StageCLI: automática o requiere aprobación.'],
            'alta_corporativo' => ['default' => 'aprobacion', 'reglas' => ['required', 'in:automatica,aprobacion'], 'descripcion' => 'Alta de clientes corporativos desde StageCLI. Las altas por mostrador o ADMIN quedan activas al instante.'],
        ],
    ];

    /** @return array<string, array<string, mixed>> agrupado por pestaña, con defaults donde no hay valor guardado */
    public static function todos(): array
    {
        $guardados = Parametro::pluck('valor', 'clave')->all();

        $resultado = [];
        foreach (self::CATALOGO as $grupo => $claves) {
            foreach ($claves as $clave => $def) {
                $resultado[$grupo][$clave] = array_key_exists("{$grupo}.{$clave}", $guardados) ? $guardados["{$grupo}.{$clave}"] : self::porDefecto($def);
            }
        }

        return $resultado;
    }

    public static function valor(string $grupo, string $clave): mixed
    {
        $def = self::CATALOGO[$grupo][$clave] ?? throw new \InvalidArgumentException("Parámetro desconocido: {$grupo}.{$clave}");
        $fila = Parametro::find("{$grupo}.{$clave}");

        return $fila ? $fila->valor : self::porDefecto($def);
    }

    /** El default del catálogo, o el de la configuración de la plataforma si el parámetro lo toma de ahí. */
    private static function porDefecto(array $def): mixed
    {
        return isset($def['default_config']) ? config($def['default_config'], $def['default']) : $def['default'];
    }

    /** Reglas de validación con prefijo de grupo (`operacion.dias_custodia`), todas opcionales: el PATCH es parcial. */
    public static function reglas(): array
    {
        $reglas = [];
        foreach (self::CATALOGO as $grupo => $claves) {
            $reglas[$grupo] = ['sometimes', 'array:'.implode(',', array_keys($claves))];
            foreach ($claves as $clave => $def) {
                $reglas["{$grupo}.{$clave}"] = ['sometimes', ...$def['reglas']];
            }
        }

        return $reglas;
    }

    /** @param  array<string, array<string, mixed>>  $datos  ya validados con `reglas()` */
    public static function guardar(array $datos): void
    {
        foreach (self::CATALOGO as $grupo => $claves) {
            foreach (array_intersect_key($datos[$grupo] ?? [], $claves) as $clave => $valor) {
                Parametro::updateOrCreate(['clave' => "{$grupo}.{$clave}"], ['valor' => $valor]);
            }
        }
    }
}
