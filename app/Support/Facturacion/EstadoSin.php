<?php

namespace App\Support\Facturacion;

use App\Models\Parametro;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\RespuestaErpbo;

/**
 * Si se puede facturar en línea: lo que dijo `api_consulta_estado_servicios` de ERPbo (730 = en
 * línea) la última vez que se consultó (el barrido de facturas, cada 5 minutos, y el "Probar
 * conexión" de Integraciones). Si ERPbo no responde también cuenta como fuera de línea.
 *
 * Mientras está fuera de línea las facturas quedan en cola sin gastar intentos (`EnviarFacturaErp`
 * ni las manda), StageADMIN muestra el aviso y, cuando vuelve, el barrido las manda todas. Si en ese
 * tiempo la sucursal entregó facturas manuales, se registran como contingencia (CAFC).
 *
 * Una consulta vale `MINUTOS_VIGENCIA`: si el barrido dejó de correr, no se frena nada por un dato
 * viejo. Se guarda en `parametro` (`erpbo.estado_sin`) sin pasar por el registro de actividad: cambia
 * cada 5 minutos y no es una configuración.
 */
class EstadoSin
{
    public const MINUTOS_VIGENCIA = 15;

    private const CLAVE = 'erpbo.estado_sin';

    /** @return array{en_linea: bool, codigo: ?int, mensaje: string, consultado_en: string, desde: string} */
    public function consultar(ErpboCliente $cliente): array
    {
        try {
            $r = $cliente->estadoServicios();

            return $this->registrar($r->codigo === RespuestaErpbo::SERVICIOS_EN_LINEA, rtrim($r->mensaje(), '. ').'.', $r->codigo);
        } catch (FacturadorNoDisponible $e) {
            return $this->registrar(false, 'ERPbo no responde ('.mb_substr($e->getMessage(), 0, 150).').', null);
        }
    }

    /**
     * Guarda el estado; `desde` es cuándo empezó (se conserva mientras no cambia).
     *
     * @return array{en_linea: bool, codigo: ?int, mensaje: string, consultado_en: string, desde: string}
     */
    public function registrar(bool $enLinea, string $mensaje, ?int $codigo): array
    {
        $anterior = $this->ultimo();
        $ahora = now()->toIso8601String();
        $estado = [
            'en_linea' => $enLinea, 'codigo' => $codigo, 'mensaje' => $mensaje, 'consultado_en' => $ahora,
            'desde' => $anterior && $anterior['en_linea'] === $enLinea ? $anterior['desde'] : $ahora,
        ];
        Parametro::withoutEvents(fn () => Parametro::updateOrCreate(['clave' => self::CLAVE], ['valor' => $estado]));

        return $estado;
    }

    /** El último estado consultado (aunque sea viejo), o null si nunca se consultó. */
    public function ultimo(): ?array
    {
        return Parametro::find(self::CLAVE)?->valor;
    }

    /** Fuera de línea según una consulta reciente. */
    public function fueraDeLinea(): bool
    {
        $e = $this->ultimo();

        return $e !== null && ! $e['en_linea'] && now()->subMinutes(self::MINUTOS_VIGENCIA)->lt($e['consultado_en']);
    }
}
