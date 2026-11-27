<?php

namespace App\Support\Log;

use App\Models\Guia;
use App\Models\GuiaTramo;
use App\Models\SolicitudCambioEntrega;
use App\Models\User;
use App\Support\Notificaciones\NotificadorGuia;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-13 Solicitudes de cambio del destinatario.
 *
 * Aplicar un cambio lo lleva a la guía y guarda lo que había (`valores_anteriores`, el "antes" de la
 * tabla): DIRECCION → nueva dirección de entrega (la zona la recalcula la base); RETIRO_SUCURSAL →
 * la guía pasa a retirarse en esa sucursal (destino nuevo y plan de tramos de nuevo). FECHA,
 * AUTORIZADO e INSTRUCCION quedan en la solicitud (la planificación de rutas y la entrega las leen).
 *
 * Las pendientes de aprobación (cambio de lugar con aprobación del servicio, o guía asegurada) las
 * aprueba o rechaza la empresa en nombre del remitente.
 */
class CambiosDestinatario
{
    public const PENDIENTES = ['PENDIENTE_APROBACION', 'PENDIENTE_PAGO'];

    public function __construct(private RedTramos $red) {}

    /** Lleva a la guía un cambio ya APLICADA (una sola vez: si ya tiene `valores_anteriores`, no repite). */
    public function aplicar(SolicitudCambioEntrega $c): void
    {
        if ($c->estado !== 'APLICADA' || $c->valores_anteriores !== null) {
            return;
        }
        $g = Guia::findOrFail($c->guia_id);
        $antes = match ($c->tipo) {
            'DIRECCION' => ['direccion' => $g->direccion_entrega_id ? DB::table('direccion')->where('id', $g->direccion_entrega_id)->selectRaw("concat_ws(' ', calle, numero) as t")->value('t') : ($g->destinatario['direccion'] ?? null)],
            'RETIRO_SUCURSAL' => ['sucursal_destino' => $this->abrev($g->sucursal_destino_id), 'sucursal_retiro' => $this->abrev($g->sucursal_retiro_id)],
            'FECHA' => ['fecha' => $g->fecha_estimada?->toDateString()],
            'AUTORIZADO' => ['autorizado' => null],
            default => ['instrucciones' => null],
        };
        DB::transaction(function () use ($c, $g, $antes) {
            if ($c->tipo === 'DIRECCION') {
                $g->update(['direccion_entrega_id' => $c->nueva_direccion_id, 'punto_entrega' => null]);
            }
            if ($c->tipo === 'RETIRO_SUCURSAL' && $c->sucursal_retiro_id !== $g->sucursal_retiro_id) {
                $cambiaDestino = $c->sucursal_retiro_id !== $g->sucursal_destino_id;
                $g->update(['sucursal_retiro_id' => $c->sucursal_retiro_id, 'sucursal_destino_id' => $c->sucursal_retiro_id]);
                if ($cambiaDestino) {
                    // Con plan de tramos, se replanifica lo pendiente; sin plan (era local), se arma.
                    GuiaTramo::where('guia_id', $g->id)->exists() ? $this->red->replanificarGuia($g->fresh()) : $this->red->planificarGuia($g->fresh());
                }
            }
            $c->update(['valores_anteriores' => $antes]);
        });
    }

    public function aprobar(SolicitudCambioEntrega $c, User $user): void
    {
        $this->exigirPendiente($c);
        DB::transaction(function () use ($c, $user) {
            $c->update(['estado' => 'APLICADA', 'resuelto_por' => $user->id, 'resuelto_en' => now()->format('Y-m-d H:i:s')]);
            $this->aplicar($c->fresh());
        });
        (new NotificadorGuia)->notificar(Guia::find($c->guia_id), 'CAMBIO_CONFIRMADO');
    }

    public function rechazar(SolicitudCambioEntrega $c, User $user, string $motivo): void
    {
        $this->exigirPendiente($c);
        $c->update(['estado' => 'RECHAZADA', 'motivo_rechazo' => $motivo, 'resuelto_por' => $user->id, 'resuelto_en' => now()->format('Y-m-d H:i:s')]);
    }

    private function exigirPendiente(SolicitudCambioEntrega $c): void
    {
        if (! in_array($c->estado, self::PENDIENTES, true)) {
            throw ValidationException::withMessages(['cambio' => 'Esa solicitud ya está resuelta ('.mb_strtolower($c->estado).').']);
        }
        if (in_array(Guia::whereKey($c->guia_id)->value('estado'), ['RUT', 'ENT', 'DEV', 'ANU'], true)) {
            throw ValidationException::withMessages(['cambio' => 'La guía ya no admite cambios.']);
        }
    }

    private function abrev(?int $id): ?string
    {
        return $id ? DB::table('branches')->where('id', $id)->value('abreviatura') : null;
    }
}
