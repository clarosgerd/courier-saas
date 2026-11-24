<?php

namespace App\Support\Notificaciones;

use App\Jobs\EnviarNotificacion;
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
