<?php

namespace App\Support\Notificaciones;

use App\Models\Guia;
use App\Support\UrlEmpresa;
use Illuminate\Support\Carbon;

/**
 * ADM-15 -- eventos que avisan al destinatario por WhatsApp y las variables de sus plantillas.
 *
 * Variables del texto: {nombre}, {guia}, {ventana}, {enlace}. Meta no usa nombres sino posiciones
 * ({{1}}, {{2}}…): al enviar, cada variable que aparece en el texto se manda en el ORDEN en que
 * aparece. La plantilla en Meta tiene que tener esas mismas variables en ese orden.
 *
 * `automatico`: si hoy lo dispara la operación. Los demás se configuran, pero se activan cuando
 * exista su disparador (ruteo de última milla, StageAIR).
 */
class EventosNotificacion
{
    public const EVENTOS = [
        'REGISTRADO' => ['nombre' => 'Registrado', 'descripcion' => 'Se creó la guía.', 'automatico' => true],
        'DIA_ENTREGA' => ['nombre' => 'Día de entrega con ventana', 'descripcion' => 'La mañana del día de entrega (07:00), con la ventana horaria.', 'automatico' => true],
        'EN_CAMINO' => ['nombre' => 'En camino', 'descripcion' => 'El envío salió a reparto (estado RUT).', 'automatico' => true],
        'A_2_PARADAS' => ['nombre' => 'A 2 paradas', 'descripcion' => 'Al mensajero le quedan 2 entregas antes de la del destinatario (al salir a ruta y al cerrar cada parada).', 'automatico' => true],
        'ENTREGADO' => ['nombre' => 'Entregado', 'descripcion' => 'Se entregó el envío (estado ENT).', 'automatico' => true],
        'INTENTO_FALLIDO' => ['nombre' => 'Intento fallido', 'descripcion' => 'No se pudo entregar (estado NEN).', 'automatico' => true],
        'CAMBIO_CONFIRMADO' => ['nombre' => 'Cambio confirmado', 'descripcion' => 'El cambio que pidió el destinatario quedó aplicado.', 'automatico' => true],
        'CAMBIO_PENDIENTE' => ['nombre' => 'Cambio pendiente de aprobación', 'descripcion' => 'El cambio pedido requiere aprobación de la empresa.', 'automatico' => true],
        'BOX_RECIBIDO' => ['nombre' => 'Paquete en Miami', 'descripcion' => 'StageBOX: la compra del casillero llegó al warehouse de Miami (con {detalle}: tienda, peso cobrable e importe).', 'automatico' => true],
        'BOX_EMBARQUE' => ['nombre' => 'Embarque del casillero', 'descripcion' => 'StageBOX: novedad del embarque del paquete ({detalle}: salió de Miami, en aduana, liberado, recibido en Bolivia).', 'automatico' => true],
        'BOX_LISTO' => ['nombre' => 'Paquete listo para retirar', 'descripcion' => 'StageBOX: el paquete del casillero está listo en la sucursal ({detalle}: monto en USD y Bs y dónde retirarlo).', 'automatico' => true],
        'GUIA_ASISTIDA' => ['nombre' => 'Guía asistida (al remitente)', 'descripcion' => 'MSG-13: el remitente recibe por WhatsApp o SMS el número de guía, el enlace de seguimiento y el total ({detalle}).', 'automatico' => true],
        'LLEGADA_AEROPUERTO' => ['nombre' => 'Llegada a aeropuerto', 'descripcion' => 'La carga aérea quedó recibida completa en el aeropuerto de destino (StageAIR).', 'automatico' => true],
    ];

    /** Estado de tracking → evento que dispara. */
    public const POR_ESTADO = ['RUT' => 'EN_CAMINO', 'ENT' => 'ENTREGADO', 'NEN' => 'INTENTO_FALLIDO'];

    public const VARIABLES = [
        'nombre' => 'Nombre del destinatario',
        'guia' => 'Número de guía',
        'ventana' => 'Ventana horaria de entrega (ej. 09:00–12:00)',
        'enlace' => 'Enlace de seguimiento en el sitio de la empresa',
        'detalle' => 'Detalle del aviso (StageBOX: "Amazon · 1,5 kg · USD 45,00")',
    ];

    /** @return array<string, string> valores de las variables para una guía */
    public static function valores(Guia $guia): array
    {
        $desde = $guia->ventana_desde ?? $guia->ventana_solicitada_desde;
        $hasta = $guia->ventana_hasta ?? $guia->ventana_solicitada_hasta;

        return [
            'nombre' => (string) ($guia->destinatario['nombre'] ?? ''),
            'guia' => (string) $guia->numero,
            'ventana' => $desde && $hasta
                ? Carbon::parse($desde)->format('H:i').'–'.Carbon::parse($hasta)->format('H:i') // hora "de reloj", tal como se escribió
                : '',
            'enlace' => UrlEmpresa::para(tenant()->dominioPrincipal(), '/?guia='.$guia->numero.'#tracking'),
            'detalle' => '',
        ];
    }

    /** Variables del texto, en orden de aparición y sin repetir: el orden de los {{n}} de Meta. */
    public static function variablesEnOrden(string $cuerpo): array
    {
        preg_match_all('/\{(\w+)\}/', $cuerpo, $m);

        return array_values(array_unique(array_intersect($m[1], array_keys(self::VARIABLES))));
    }

    /** Variables usadas que no existen (para validar el editor). */
    public static function variablesDesconocidas(string $cuerpo): array
    {
        preg_match_all('/\{(\w+)\}/', $cuerpo, $m);

        return array_values(array_unique(array_diff($m[1], array_keys(self::VARIABLES))));
    }

    public static function renderizar(string $cuerpo, array $valores): string
    {
        return preg_replace_callback('/\{(\w+)\}/', fn ($x) => $valores[$x[1]] ?? $x[0], $cuerpo);
    }

    /** @return list<string> parámetros posicionales para Meta */
    public static function parametros(string $cuerpo, array $valores): array
    {
        return array_map(fn ($v) => (string) ($valores[$v] ?? ''), self::variablesEnOrden($cuerpo));
    }

    /** Datos de ejemplo para la vista previa del editor. */
    public static function ejemplo(): array
    {
        return [
            'nombre' => 'Pedro Mamani',
            'guia' => '100245',
            'ventana' => '09:00–12:00',
            'enlace' => UrlEmpresa::para(tenant()->dominioPrincipal(), '/?guia=100245#tracking'),
            'detalle' => 'Amazon · 1,5 kg · USD 45,00',
        ];
    }
}
