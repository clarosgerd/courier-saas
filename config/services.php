<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | WhatsApp (autogestión del destinatario, fase 8 de STAGE-CARGO)
    |--------------------------------------------------------------------------
    |
    | 'driver' => 'log' (default) escribe en el log en vez de llamar a un
    | proveedor real -- mismo criterio que el driver 'log' de Mail, para no
    | romper nada mientras no haya credenciales. 'meta' llama a la Cloud API
    | de Meta directo (requiere una cuenta de WhatsApp Business verificada +
    | un número + un token de Meta for Developers). Los mensajes iniciados
    | por la empresa (no una respuesta dentro de la ventana de 24h) tienen
    | que usar una plantilla ya aprobada en Meta Business Manager -- el
    | nombre de esa plantilla se configura abajo, el texto/formato se aprueba
    | aparte, no es algo que el código controle.
    |
    */
    // StageADMIN · ADM-13 -- facturación electrónica: 'simulado' (default, no vale ante el SIN) o
    // 'erpbo' (facturas reales). Las credenciales de ERPbo son de cada empresa (StageADMIN →
    // Integraciones → Facturación); acá solo lo común: la URL (pruebas o producción) y tiempos.
    'facturacion' => [
        'driver' => env('FACTURACION_DRIVER', 'simulado'),
    ],
    'erpbo' => [
        'url' => env('ERPBO_URL', 'https://des-compra-venta.eerpbo.com'),
        'timeout' => (int) env('ERPBO_TIMEOUT', 30),
        'verify_ssl' => (bool) env('ERPBO_VERIFY_SSL', true),
        // Solo desarrollo (`php artisan erpbo:sondear`): credenciales del entorno de pruebas.
        'prueba' => [
            'nit' => env('ERPBO_PRUEBA_NIT'),
            'usuario' => env('ERPBO_PRUEBA_USUARIO'),
            'password' => env('ERPBO_PRUEBA_PASSWORD'),
            'imeimac' => env('ERPBO_PRUEBA_IMEIMAC'),
        ],
    ],

    // ADM-04: valor por defecto de `operacion.exigir_dispositivo` para las empresas nuevas (los
    // mensajeros solo operan desde un celular registrado y aprobado). Cada empresa lo cambia.
    'dispositivos' => [
        'exigir_por_defecto' => (bool) env('STAGEADMIN_EXIGIR_DISPOSITIVO', true),
    ],

    // Apps móviles (NexsolCargo): versión vigente de cada app y de dónde se descarga el APK. La app
    // se identifica con `X-App` y manda su versión en `X-App-Version` (ver EnsureVersionApp): si le
    // falta un cambio de versión mayor o menor (1.1.x → 1.2.0) queda bloqueada hasta actualizar; si
    // solo le falta un parche (1.1.1 → 1.1.2) sigue trabajando con un aviso. Una sola app para todas
    // las empresas, por eso es configuración de la plataforma y no de cada empresa.
    'apps_moviles' => [
        'nc-messenger' => [
            'nombre' => 'NexsolCargo Messenger',
            'version' => env('NC_MESSENGER_VERSION', '1.0.0'),
            'apk_url' => env('NC_MESSENGER_APK_URL'),
            'notas' => env('NC_MESSENGER_NOTAS'),
        ],
    ],

    // Cobros por QR: `simulado` (desarrollo y pruebas) o `sip` (SIP de MC4). Las credenciales son
    // de cada empresa (StageADMIN → Integraciones → Cobro con QR); acá solo lo común a todas.
    'qr' => [
        'driver' => env('QR_DRIVER', 'simulado'),
        'sip' => [
            'auth_url' => env('SIP_AUTH_URL', 'https://sip.mc4.com.bo:8443/autenticacion/v1/'),
            'api_url' => env('SIP_API_URL', 'https://sip.mc4.com.bo:8443/api/v1/'),
            'verify_ssl' => (bool) env('SIP_VERIFY_SSL', true),
            'timeout' => (int) env('SIP_TIMEOUT', 20),
        ],
    ],

    // LOG-20: lectura del manifiesto por foto con Claude (visión). Sin clave, solo Excel.
    'lectura_manifiestos' => [
        'driver' => env('LECTURA_MANIFIESTOS_DRIVER', 'claude'),
        'api_key' => env('ANTHROPIC_API_KEY'),
        'modelo' => env('LECTURA_MANIFIESTOS_MODELO', 'claude-opus-5-5'),
    ],

    // MSG-13: SMS al remitente de una guía asistida ('log' hasta contratar un proveedor).
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
    ],

    'whatsapp' => [
        'driver' => env('WHATSAPP_DRIVER', 'log'),
        'meta' => [
            'token' => env('WHATSAPP_META_TOKEN'),
            'phone_number_id' => env('WHATSAPP_META_PHONE_NUMBER_ID'),
            'api_version' => env('WHATSAPP_META_API_VERSION', 'v21.0'),
            'base_url' => env('WHATSAPP_META_BASE_URL', 'https://graph.facebook.com'),
            // Webhook (ADM-15): app secret para verificar X-Hub-Signature-256 y token de verificación
            // de la suscripción (el que se carga en la app de Meta).
            'app_secret' => env('WHATSAPP_META_APP_SECRET'),
            'verify_token' => env('WHATSAPP_META_VERIFY_TOKEN'),
        ],
        'plantilla_enlace_destinatario' => env('WHATSAPP_PLANTILLA_ENLACE_DESTINATARIO', 'enlace_destinatario'),
        // StageADMIN · ADM-10: respuesta a una solicitud de alta de cliente. {{1}} = nombre, {{2}} = empresa
        // ({{3}} = motivo, solo en el rechazo).
        'plantilla_cliente_aprobado' => env('WHATSAPP_PLANTILLA_CLIENTE_APROBADO', 'cliente_aprobado'),
        'plantilla_cliente_rechazado' => env('WHATSAPP_PLANTILLA_CLIENTE_RECHAZADO', 'cliente_rechazado'),
        // StageCLI · CLI-18: aviso al remitente. {{1}} = empresa, {{2}} = guía, {{3}} = destinatario, {{4}} = estado.
        // StageCLI · CLI-18: invitación a un usuario del NIT. {{1}} = nombre, {{2}} = cuenta, {{3}} = empresa.
        'plantilla_invitacion_cliente' => env('WHATSAPP_PLANTILLA_INVITACION_CLIENTE', 'invitacion_cliente'),
        // StageCLI · alta de servicio resuelta. {{1}} = servicio, {{2}} = empresa ({{3}} = motivo, solo el rechazo).
        'plantilla_servicio_habilitado' => env('WHATSAPP_PLANTILLA_SERVICIO_HABILITADO', 'servicio_habilitado'),
        'plantilla_servicio_rechazado' => env('WHATSAPP_PLANTILLA_SERVICIO_RECHAZADO', 'servicio_rechazado'),
        // StageCLI · CLI-16: novedad de un reclamo. {{1}} = Nº de reclamo, {{2}} = guía, {{3}} = novedad (estado o mensaje).
        'plantilla_reclamo_actualizado' => env('WHATSAPP_PLANTILLA_RECLAMO_ACTUALIZADO', 'reclamo_actualizado'),
        // StageCLI · CLI-17: al que devuelve. {{1}} = nombre, {{2}} = empresa, {{3}} = guía de retorno, {{4}} = enlace.
        'plantilla_devolucion_enlace' => env('WHATSAPP_PLANTILLA_DEVOLUCION_ENLACE', 'devolucion_enlace'),
        'plantilla_aviso_remitente' => env('WHATSAPP_PLANTILLA_AVISO_REMITENTE', 'aviso_remitente'),
        // StageCLI · CLI-01/02: código de acceso (plantilla de autenticación de Meta). {{1}} = código.
        'plantilla_codigo_acceso' => env('WHATSAPP_PLANTILLA_CODIGO_ACCESO', 'codigo_acceso'),
        // ADM-21: constancia de entrega en ventanilla. {{1}} = guía, {{2}} = quién retiró, {{3}} = fecha y hora.
        'plantilla_constancia_entrega' => env('WHATSAPP_PLANTILLA_CONSTANCIA_ENTREGA', 'constancia_entrega'),
        // StageBOX: "¿es tuyo este paquete?" a los clientes posibles. {{1}} = nombre, {{2}} = tracking, {{3}} = código del paquete.
        'plantilla_box_paquete_sin_identificar' => env('WHATSAPP_PLANTILLA_BOX_SIN_IDENTIFICAR', 'box_paquete_sin_identificar'),
        // ADM-23: respuesta a un mensaje de Contáctenos. {{1}} = nombre, {{2}} = número del mensaje, {{3}} = respuesta.
        'plantilla_respuesta_contacto' => env('WHATSAPP_PLANTILLA_RESPUESTA_CONTACTO', 'respuesta_contacto'),
        // LOG-17: la guía se dividió en dos ({{1}} original, {{2}} nueva, {{3}} motivo).
        'plantilla_guia_dividida' => env('WHATSAPP_PLANTILLA_GUIA_DIVIDIDA', 'guia_dividida'),
    ],

];
