<?php

namespace App\Support\Facturacion;

use App\Jobs\EnviarFacturaErp;
use App\Models\Factura;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\ErpboError;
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
 * Con ERPbo, antes de mandar nada se consulta si el SIN está en línea (`EstadoSin`): fuera de línea
 * no se manda nada; cuando vuelve se mandan todas las que esperaban.
 *
 * Las que esperan configuración se reencolan al guardar la configuración (`reencolarConfiguracion`).
 */
class ColaFacturas
{
    public const MINUTOS_TRABADA = 15;

    public const MINUTOS_SIN_SALIR = 10;

    public const MINUTOS_SIN_CONEXION = 90;

    /** @return array{trabadas: int, sin_enviar: int, sin_conexion: int, sin_en_linea: ?bool} */
    public function barrer(): array
    {
        // Con ERPbo: primero, si el SIN está en línea. Fuera de línea no se manda nada (quedan en
        // cola); al volver se mandan todas las que esperaban, sin esperar su turno.
        $sin = $this->consultarSin();
        $volvio = $sin !== null && $sin['antes'] === false && $sin['ahora'];
        $enviar = $sin === null || $sin['ahora'];

        $trabadas = Factura::where('estado', 'ENVIADA')->where('ultimo_intento_en', '<', now()->subMinutes(self::MINUTOS_TRABADA))->pluck('id');
        foreach ($trabadas as $id) {
            Factura::whereKey($id)->where('estado', 'ENVIADA')->update([
                'estado' => 'PENDIENTE', 'error_tipo' => 'CONEXION', 'ultimo_error' => 'ERPbo no responde: el envío se cortó a mitad; se reenvía (ERPbo no la duplica).',
            ]);
            if ($enviar) {
                EnviarFacturaErp::dispatch($id);
            }
        }

        $sinEnviar = Factura::where('estado', 'PENDIENTE')->where('intentos', 0)->whereNull('error_tipo')
            ->where('created_at', '<', now()->subMinutes(self::MINUTOS_SIN_SALIR))->pluck('id');
        $sinConexion = Factura::where('estado', 'PENDIENTE')->where('error_tipo', 'CONEXION')
            ->when(! $volvio, fn ($q) => $q->where(fn ($w) => $w->whereNull('ultimo_intento_en')->orWhere('ultimo_intento_en', '<', now()->subMinutes(self::MINUTOS_SIN_CONEXION))))
            ->pluck('id');
        if ($enviar) {
            foreach ($sinEnviar->concat($sinConexion)->unique() as $id) {
                EnviarFacturaErp::dispatch($id);
            }
        }

        return ['trabadas' => $trabadas->count(), 'sin_enviar' => $sinEnviar->count(), 'sin_conexion' => $sinConexion->count(), 'sin_en_linea' => $sin['ahora'] ?? null];
    }

    /**
     * Estado del SIN antes y ahora (null si la empresa no factura con ERPbo o no se pudo consultar).
     *
     * @return array{antes: ?bool, ahora: bool}|null
     */
    private function consultarSin(): ?array
    {
        if (config('services.facturacion.driver') !== 'erpbo' || ! ($cliente = ErpboCliente::deEmpresa())) {
            return null;
        }
        $estado = app(EstadoSin::class);
        $antes = $estado->ultimo()['en_linea'] ?? null;
        try {
            return ['antes' => $antes, 'ahora' => $estado->consultar($cliente)['en_linea']];
        } catch (ErpboError) {
            return null; // credenciales rechazadas: lo muestra cada factura
        }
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
