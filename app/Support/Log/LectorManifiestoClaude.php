<?php

namespace App\Support\Log;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\RateLimitException;
use Illuminate\Validation\ValidationException;

/**
 * Lectura del manifiesto con Claude (visión + salida estructurada): devuelve las filas con las
 * columnas de la plantilla y la confianza de cada una. Necesita ANTHROPIC_API_KEY
 * (LECTURA_MANIFIESTOS_DRIVER=claude).
 */
class LectorManifiestoClaude implements LectorManifiesto
{
    private const SISTEMA = <<<'TXT'
        Lees fotos de manifiestos de envío de una empresa de courier de Bolivia: hojas escritas a mano o impresas
        con una fila por envío. Transcribe cada fila a los campos pedidos, tal como está escrito, sin inventar
        datos: si un campo no está o no se lee, déjalo vacío. Ciudades: usa el código si está (LPB, VVI, CBB,
        SRE, ORU, PTI, TJA, TDD, CIJ) o el nombre tal como aparece. Celulares bolivianos: 8 dígitos. Pesos en kg
        con punto decimal. Modalidad de pago: PREPAGO si dice pagado/cancelado, COLLECT si dice por cobrar o
        paga destino; vacío si no se indica. Cobrado en origen: el monto si la fila dice que se cobró.
        Por cada fila da una confianza de 0 a 1: baja si hay letras dudosas, tachones o campos ilegibles.
        No incluyas filas de títulos, totales ni firmas.
        TXT;

    /** clave de la plantilla => descripción para el modelo */
    private const CAMPOS = [
        'numero_guia' => 'Número de guía de talonario impreso en la hoja, si lo hay',
        'remitente_doc' => 'Carnet o NIT del remitente', 'remitente_nombre' => 'Nombre del remitente',
        'remitente_celular' => 'Celular del remitente', 'destinatario_nombre' => 'Nombre del destinatario',
        'destinatario_celular' => 'Celular del destinatario', 'destinatario_direccion' => 'Dirección de entrega',
        'ciudad_destino' => 'Ciudad de destino (código o nombre)', 'servicio' => 'Servicio, si se indica',
        'piezas' => 'Cantidad de bultos', 'peso_kg' => 'Peso total en kg', 'tipo_envio' => 'SOBRE, CAJA_AEREA o CAJA_TERRESTRE si se indica',
        'categoria' => 'Categoría del contenido si se indica', 'modalidad_pago' => 'PREPAGO o COLLECT', 'cobrado_bs' => 'Monto cobrado en origen (Bs)',
        'medio_cobro' => 'EFECTIVO o QR si se indica',
    ];

    public function leer(string $contenido, string $mime): array
    {
        $fila = ['type' => 'object', 'additionalProperties' => false,
            'properties' => [...array_map(fn ($d) => ['type' => 'string', 'description' => $d], self::CAMPOS),
                'confianza' => ['type' => 'number', 'description' => 'Confianza de la lectura de la fila, de 0 a 1']],
            'required' => [...array_keys(self::CAMPOS), 'confianza']];
        $esquema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['filas'],
            'properties' => ['filas' => ['type' => 'array', 'items' => $fila]]];

        try {
            $m = (new Client(apiKey: (string) config('services.lectura_manifiestos.api_key')))->beta->messages->create(
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $mime, 'data' => base64_encode($contenido)]],
                    ['type' => 'text', 'text' => 'Transcribe las filas de este manifiesto.'],
                ]]],
                model: (string) config('services.lectura_manifiestos.modelo'),
                // Si el modelo declina por política, el servidor reintenta con su modelo de respaldo.
                fallbacks: 'default',
                outputConfig: ['format' => ['type' => 'json_schema', 'schema' => $esquema]],
                system: self::SISTEMA,
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (RateLimitException) {
            throw ValidationException::withMessages(['foto' => 'El servicio de lectura está ocupado: probá de nuevo en un minuto.']);
        } catch (APIConnectionException) {
            throw ValidationException::withMessages(['foto' => 'No se pudo conectar con el servicio de lectura: revisá la conexión y probá de nuevo.']);
        } catch (APIStatusException $e) {
            report($e);
            throw ValidationException::withMessages(['foto' => 'El servicio de lectura no pudo leer la foto.']);
        }
        if ($m->stopReason === 'refusal') {
            throw ValidationException::withMessages(['foto' => 'No se pudo leer esta foto: subí el Excel o cargá las guías a mano.']);
        }
        if ($m->stopReason === 'max_tokens') {
            throw ValidationException::withMessages(['foto' => 'La hoja tiene demasiadas filas para una sola foto: dividila en varias fotos.']);
        }
        $json = null;
        foreach ($m->content as $b) {
            if ($b->type === 'text') {
                $json = json_decode($b->text, true);
                break;
            }
        }
        if (! is_array($json) || ! isset($json['filas']) || ! is_array($json['filas'])) {
            throw ValidationException::withMessages(['foto' => 'No se pudo leer el manifiesto en la foto.']);
        }

        return array_values(array_map(fn (array $f) => [
            'datos' => array_map(fn ($v) => trim((string) $v), array_intersect_key($f, self::CAMPOS)),
            'confianza' => max(0.0, min(1.0, round((float) ($f['confianza'] ?? 0), 3))),
        ], $json['filas']));
    }
}
