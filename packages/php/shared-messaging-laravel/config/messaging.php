<?php

// Lo que solo se apaga con un valor explícito (false, 0, off, no): vacío, `null` o mal escrito sigue
// encendido.
$unlessDisabled = static function (string $variable): bool {
    $value = env($variable);

    return $value !== false && ! in_array(strtolower(trim((string) $value)), ['false', '0', 'off', 'no'], true);
};

return [

    'app' => env('MAYA_MESSAGING_APP', env('APP_NAME', 'unknown')),

    'connection' => [
        'host'     => env('RABBITMQ_HOST', 'maya_rabbitmq'),
        'port'     => (int) env('RABBITMQ_PORT', 5672),
        // Sin default inseguro: cada servicio debe declarar su propio usuario
        // RabbitMQ (principio de mínimo privilegio). MessagingServiceProvider
        // falla en boot si faltan fuera de testing.
        'user'     => env('RABBITMQ_USER'),
        'password' => env('RABBITMQ_PASSWORD'),
        'vhost'    => env('RABBITMQ_VHOST', '/'),
        'heartbeat'        => (int) env('RABBITMQ_HEARTBEAT', 60),
        // Límite para abrir la conexión: es lo que espera una petición web si el broker no responde.
        'connection_timeout' => (float) env('RABBITMQ_CONNECTION_TIMEOUT', 1.0),
        'read_write_timeout' => (float) env('RABBITMQ_RW_TIMEOUT', 3.0),
        // Segundos sin volver a intentar publicar tras un fallo de conexión; mientras, los mensajes
        // van a la cola de reintentos y los logs, al log local. 0 = intentarlo siempre.
        'cooldown' => (int) env('RABBITMQ_COOLDOWN', 10),
    ],

    'exchanges' => [
        'logs'          => env('MAYA_MESSAGING_EX_LOGS', 'maya.logs'),
        'notifications' => env('MAYA_MESSAGING_EX_NOTIFICATIONS', 'maya.notifications'),
        'alerts'        => env('MAYA_MESSAGING_EX_ALERTS', 'maya.alerts'),
        'audit'         => env('MAYA_MESSAGING_EX_AUDIT', 'maya.audit'),
    ],

    /*
    | Colas estándar (estándar de mensajería Maya: maya_platform/messaging/topology.yaml).
    | Los consumidores leen su cola de aquí, nunca de un literal. Las crea la infraestructura
    | (las apps no declaran nada); añadir una cola = entrada en topology.yaml + clave aquí.
    */
    'queues' => [
        'logs_ingest'          => env('MAYA_QUEUE_LOGS_INGEST', 'logs.ingest'),
        'notifications_ingest' => env('MAYA_QUEUE_NOTIFICATIONS_INGEST', 'notifications.ingest'),
        'notifications_email'  => env('MAYA_QUEUE_NOTIFICATIONS_EMAIL', 'notifications.email'),
        'audit_ingest'         => env('MAYA_QUEUE_AUDIT_INGEST', 'audit.ingest'),
    ],

    'publish' => [
        'confirm' => $unlessDisabled('MAYA_MESSAGING_CONFIRM'),
        'mandatory' => (bool) env('MAYA_MESSAGING_MANDATORY', false),
    ],

    'consumer' => [
        // Los mensajes más grandes van a la DLQ sin abrirlos. Una app que reciba mensajes válidos mayores
        // (maya_audit) fija aquí su tope y da memoria a su consumidor: abiertos ocupan hasta 50 veces más.
        'max_message_bytes' => (int) env('MAYA_MESSAGING_MAX_MESSAGE_BYTES', 1_048_576),
    ],

    'retry' => [
        // Cola de Laravel donde se encolan los reintentos de publish (RetryAmqpPublishJob).
        // null → la cola por defecto de la app (QUEUE_CONNECTION); si esta es `rabbitmq`,
        // se usa `database`. Tiene que existir un `queue:work` que la procese.
        'connection' => env('MAYA_MESSAGING_RETRY_CONNECTION'),
    ],

    // Auditoría de AbstractAuditableModelObserver. En las pruebas de una app se suele desactivar.
    'audit_enabled' => $unlessDisabled('MAYA_AUDIT_ENABLED'),

    // Zona horaria IANA de `occurred_at` y de las fechas de los payloads de auditoría. null → UTC.
    'audit_timestamp_timezone' => env('MAYA_AUDIT_TIMESTAMP_TIMEZONE'),

    'notifications' => [
        'valid_channels' => explode(',', env('MAYA_NOTIFICATION_CHANNELS', 'app,email,webhook,slack')),
    ],

    'logging' => [
        'channel_name' => env('MAYA_MESSAGING_LOG_CHANNEL', 'rabbit'),
        'minimum_level' => env('MAYA_MESSAGING_LOG_LEVEL', 'warning'),
        // Canal de los avisos de la propia mensajería y de los logs que no se pudieron publicar.
        // null → el canal por defecto de la app sin los canales que publican en RabbitMQ.
        'fallback_channel' => env('MAYA_MESSAGING_FALLBACK_LOG_CHANNEL'),
        'map_levels' => [
            'emergency' => 'critical',
            'alert'     => 'critical',
            'critical'  => 'critical',
            'error'     => 'high',
            'warning'   => 'medium',
            'notice'    => 'low',
            'info'      => 'low',
            'debug'     => 'other',
        ],
    ],
];
