<?php

namespace App\Support\Cli;

use App\Models\Cliente;

/**
 * StageCLI · CLI-18 Notificaciones: matriz evento × canal de los avisos al remitente.
 * Sin preferencias guardadas valen las de por defecto (WhatsApp cuando se entrega, falla o el
 * destinatario cambia algo). PUSH se guarda pero todavía no se envía (sin notificaciones push web).
 */
class PreferenciasNotificacion
{
    public const EVENTOS = [
        'REGISTRADO' => 'Registrado',
        'RECOGIDO' => 'Recogido',
        'EN_CAMINO' => 'En camino',
        'ENTREGADO' => 'Entregado',
        'INTENTO_FALLIDO' => 'Intento fallido',
        'CAMBIO_DESTINATARIO' => 'Cambio del destinatario',
    ];

    public const CANALES = ['WHATSAPP' => 'WhatsApp', 'EMAIL' => 'Correo', 'PUSH' => 'Push'];

    public const POR_DEFECTO = [
        'REGISTRADO' => [], 'RECOGIDO' => [], 'EN_CAMINO' => [],
        'ENTREGADO' => ['WHATSAPP'], 'INTENTO_FALLIDO' => ['WHATSAPP'], 'CAMBIO_DESTINATARIO' => ['WHATSAPP'],
    ];

    /** Estado de la guía → evento del remitente. */
    public const POR_ESTADO = ['REC' => 'RECOGIDO', 'RUT' => 'EN_CAMINO', 'ENT' => 'ENTREGADO', 'NEN' => 'INTENTO_FALLIDO'];

    /** @return array<string, list<string>> */
    public static function de(Cliente $cliente): array
    {
        $guardadas = (array) ($cliente->preferencias_notificacion ?? []);

        return collect(self::EVENTOS)->mapWithKeys(fn ($n, $evento) => [
            $evento => array_values(array_intersect(array_keys(self::CANALES), $guardadas[$evento] ?? self::POR_DEFECTO[$evento])),
        ])->all();
    }

    public static function quiere(Cliente $cliente, string $evento, string $canal): bool
    {
        return in_array($canal, self::de($cliente)[$evento] ?? [], true);
    }

    /** La matriz para la pantalla: cada evento con cada canal en sí/no. */
    public static function matriz(Cliente $cliente): array
    {
        $prefs = self::de($cliente);

        return [
            'canales' => collect(self::CANALES)->map(fn ($n, $c) => ['codigo' => $c, 'nombre' => $n])->values(),
            'eventos' => collect(self::EVENTOS)->map(fn ($nombre, $evento) => [
                'codigo' => $evento, 'nombre' => $nombre,
                'canales' => collect(self::CANALES)->mapWithKeys(fn ($n, $c) => [$c => in_array($c, $prefs[$evento], true)]),
            ])->values(),
        ];
    }
}
