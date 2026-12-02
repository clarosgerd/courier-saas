<?php

namespace App\Support\Notificaciones;

use App\Jobs\EnviarNotificacion;
use App\Jobs\EnviarSms;
use App\Models\Guia;
use App\Models\Notificacion;
use App\Models\PlantillaNotificacion;

/**
 * ADM-15 -- avisa al destinatario de una guía por WhatsApp según la plantilla del evento.
 *
 * Solo si la plantilla está activa, APROBADA en Meta y con su nombre de plantilla en Meta; si no,
 * no se envía nada (sin plantilla configurada la empresa simplemente no usa ese aviso). Cada envío
 * queda en `notificacion` (para la estadística y el historial de la guía) y sale en cola.
 */
class NotificadorGuia
{
    /** @param  array<string, string>  $sobrescribir  variables a reemplazar (ej. la ventana de la tarea de ruta) */
    public function notificar(Guia $guia, string $evento, array $sobrescribir = []): ?Notificacion
    {
        $plantilla = PlantillaNotificacion::where('evento', $evento)->where('canal', 'WHATSAPP')
            ->where('activa', true)->where('estado_meta', 'APROBADA')->whereNotNull('plantilla_ext')->first();
        $celular = $guia->destinatario['telefono'] ?? null;

        if (! $plantilla || ! $celular) {
            return null;
        }

        return $this->enviar($plantilla, $celular, [...EventosNotificacion::valores($guia), ...$sobrescribir], $guia->id);
    }

    /**
     * MSG-13: el aviso al remitente de una guía asistida (número, enlace de seguimiento y total), por
     * WhatsApp (plantilla GUIA_ASISTIDA aprobada en Meta) o por SMS (plantilla GUIA_ASISTIDA de SMS
     * si la empresa la escribió; si no, un texto por defecto). Sin celular, no se envía.
     */
    public function notificarRemitente(Guia $guia, string $celular, string $nombre, string $canal): ?Notificacion
    {
        if (trim($celular) === '') {
            return null;
        }
        $valores = [...EventosNotificacion::valores($guia), 'nombre' => $nombre,
            'detalle' => 'Total Bs '.number_format((float) $guia->importe_total, 2, ',', '.')];
        if ($canal === 'WHATSAPP') {
            $plantilla = PlantillaNotificacion::where('evento', 'GUIA_ASISTIDA')->where('canal', 'WHATSAPP')
                ->where('activa', true)->where('estado_meta', 'APROBADA')->whereNotNull('plantilla_ext')->first();

            return $plantilla ? $this->enviar($plantilla, $celular, $valores, $guia->id) : null;
        }
        $plantilla = PlantillaNotificacion::where('evento', 'GUIA_ASISTIDA')->where('canal', 'SMS')->where('activa', true)->first();
        $cuerpo = $plantilla?->cuerpo ?? 'Hola {nombre}, tu envío quedó registrado con la guía {guia} ({detalle}). Síguelo en {enlace}';
        $n = Notificacion::create(['guia_id' => $guia->id, 'plantilla_id' => $plantilla?->id, 'evento' => 'GUIA_ASISTIDA', 'canal' => 'SMS',
            'destino' => $celular, 'contenido' => EventosNotificacion::renderizar($cuerpo, $valores), 'estado' => 'PENDIENTE']);
        EnviarSms::dispatch($n->id)->afterCommit();

        return $n;
    }

    /** También lo usa "Enviar prueba" del editor (sin guía). */
    public function enviar(PlantillaNotificacion $plantilla, string $celular, array $valores, ?string $guiaId = null): Notificacion
    {
        $notificacion = Notificacion::create([
            'guia_id' => $guiaId,
            'plantilla_id' => $plantilla->id,
            'evento' => $plantilla->evento,
            'canal' => 'WHATSAPP',
            'destino' => $celular,
            'contenido' => EventosNotificacion::renderizar($plantilla->cuerpo, $valores),
            'estado' => 'PENDIENTE',
        ]);

        EnviarNotificacion::dispatch($notificacion->id, EventosNotificacion::parametros($plantilla->cuerpo, $valores))->afterCommit();

        return $notificacion;
    }
}
