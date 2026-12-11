<?php

namespace App\Support\Facturacion;

use App\Jobs\EnviarFacturaErp;
use App\Models\Factura;
use Illuminate\Support\Facades\Queue;

/**
 * Lo que mantiene viva la cola de facturas sin intervención (`facturas:barrer`, cada 5 minutos):
 *
 * - Trabadas en ENVIADA más de 15 minutos (se cayó el worker a mitad del envío): vuelven a
 *   PENDIENTE y se reenvían. ERPbo devuelve la misma factura si el `idTransaccion` ya existe, así
 *   que reenviar no duplica.
 * - PENDIENTES que nunca salieron (la cola estaba caída al cobrar): se mandan.
 * - Sin respuesta de ERPbo que ya agotaron los reintentos de la cola: se reintentan cada hora y media
 *   (más que la espera más larga de la cola, para no pisarse con su último reintento).
 *
 * Las que esperan configuración se reencolan al guardar la configuración (`reencolarConfiguracion`).
 */
class ColaFacturas
{
    public const MINUTOS_TRABADA = 15;

    public const MINUTOS_SIN_SALIR = 10;

    public const MINUTOS_SIN_CONEXION = 90;

    /** @return array{trabadas: int, sin_enviar: int, sin_conexion: int} */
    public function barrer(): array
    {
        $trabadas = Factura::where('estado', 'ENVIADA')->where('ultimo_intento_en', '<', now()->subMinutes(self::MINUTOS_TRABADA))->pluck('id');
        foreach ($trabadas as $id) {
            Factura::whereKey($id)->where('estado', 'ENVIADA')->update([
                'estado' => 'PENDIENTE', 'error_tipo' => 'CONEXION', 'ultimo_error' => 'ERPbo no responde: el envío se cortó a mitad; se reenvía (ERPbo no la duplica).',
            ]);
            EnviarFacturaErp::dispatch($id);
        }

        $sinEnviar = Factura::where('estado', 'PENDIENTE')->where('intentos', 0)->whereNull('error_tipo')
            ->where('created_at', '<', now()->subMinutes(self::MINUTOS_SIN_SALIR))->pluck('id');
        $sinConexion = Factura::where('estado', 'PENDIENTE')->where('error_tipo', 'CONEXION')
            ->where('ultimo_intento_en', '<', now()->subMinutes(self::MINUTOS_SIN_CONEXION))->pluck('id');
        foreach ($sinEnviar->concat($sinConexion) as $id) {
            EnviarFacturaErp::dispatch($id);
        }

        return ['trabadas' => $trabadas->count(), 'sin_enviar' => $sinEnviar->count(), 'sin_conexion' => $sinConexion->count()];
    }

    /** Se guardó la configuración de facturación: vuelven a la cola las que la estaban esperando. */
    public function reencolarConfiguracion(): int
    {
        $ids = Factura::where('estado', 'PENDIENTE')->where('error_tipo', 'CONFIGURACION')->pluck('id');
        foreach ($ids as $id) {
            try {
                Queue::push(new EnviarFacturaErp($id));
            } catch (\Throwable) {
                // Cola `sync` (desarrollo): el envío corre acá mismo y, si ERPbo no responde, el job
                // lanza para que la cola reintente. La factura ya quedó con su error; guardar la
                // configuración no tiene que fallar por eso.
            }
        }

        return $ids->count();
    }
}
