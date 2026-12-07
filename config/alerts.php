<?php

/*
|--------------------------------------------------------------------------
| Tipos de alerta
|--------------------------------------------------------------------------
| roles: quién la recibe por defecto (el Administrador recibe todas).
| channels: panel | push | whatsapp | email. Se pueden cambiar en el panel.
*/

return [
    'types' => [
        'order_created' => [
            'label' => 'Pedido cerrado',
            'severity' => 'media',
            'roles' => ['Supervisor', 'Asesor'],
            'channels' => ['panel', 'push'],
        ],
        'payment_confirmed' => [
            'label' => 'Pago confirmado',
            'severity' => 'media',
            'roles' => ['Supervisor', 'Asesor'],
            'channels' => ['panel', 'push'],
        ],
        'payment_review' => [
            'label' => 'Pago por validar',
            'severity' => 'alta',
            'roles' => ['Supervisor', 'Asesor'],
            'channels' => ['panel', 'push'],
        ],
        'payment_failed' => [
            'label' => 'Pago fallido o con diferencia',
            'severity' => 'alta',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'ai_handoff' => [
            'label' => 'La IA derivó a un asesor',
            'severity' => 'media',
            'roles' => ['Supervisor', 'Asesor'],
            'channels' => ['panel', 'push'],
        ],
        'customer_upset' => [
            'label' => 'Cliente molesto o reclamo',
            'severity' => 'alta',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'sales_opportunity' => [
            'label' => 'Oportunidad de venta',
            'severity' => 'baja',
            'roles' => ['Supervisor', 'Asesor'],
            'channels' => ['panel'],
        ],
        'flow_alert' => [
            'label' => 'Alerta de un flujo',
            'severity' => 'media',
            'roles' => ['Supervisor', 'Asesor'],
            'channels' => ['panel', 'push'],
        ],
        'message_failed' => [
            'label' => 'Mensaje que no se envió',
            'severity' => 'media',
            'roles' => ['Supervisor'],
            'channels' => ['panel'],
        ],
        'group_event' => [
            'label' => 'Grupo de WhatsApp: solicitud, suspensión o error',
            'severity' => 'media',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'personal_whatsapp_down' => [
            'label' => 'Se desconectó un WhatsApp personal (QR)',
            'severity' => 'alta',
            'roles' => [],
            'channels' => ['panel', 'push'],
        ],
        'ai_error' => [
            'label' => 'La IA no pudo responder',
            'severity' => 'alta',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'whatsapp_token_invalid' => [
            'label' => 'Token de WhatsApp inválido o vencido',
            'severity' => 'critica',
            'roles' => [],
            'channels' => ['panel', 'push', 'email'],
        ],
        'webhook_silent' => [
            'label' => 'WhatsApp no envía eventos',
            'severity' => 'alta',
            'roles' => [],
            'channels' => ['panel', 'push'],
        ],
        'queue_stuck' => [
            'label' => 'Cola de trabajos detenida',
            'severity' => 'critica',
            'roles' => [],
            'channels' => ['panel', 'push', 'email'],
        ],
        'catalog_sync_failed' => [
            'label' => 'Falló la sincronización del catálogo externo',
            'severity' => 'alta',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'backup_failed' => [
            'label' => 'Falló la copia de seguridad',
            'severity' => 'critica',
            'roles' => [],
            'channels' => ['panel', 'push', 'email'],
        ],
        'survey_low' => [
            'label' => 'Calificación baja de un cliente',
            'severity' => 'alta',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'order_sync_failed' => [
            'label' => 'Un pedido no llegó al otro sistema',
            'severity' => 'alta',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'order_external_cancelled' => [
            'label' => 'El otro sistema canceló un pedido',
            'severity' => 'alta',
            'roles' => ['Supervisor', 'Asesor'],
            'channels' => ['panel', 'push'],
        ],
        'chat_assigned' => [
            'label' => 'Te asignaron un chat',
            'severity' => 'media',
            'roles' => [],
            'channels' => ['panel', 'push'],
        ],
        'customer_message' => [
            'label' => 'Mensaje nuevo en un chat asignado a ti',
            'severity' => 'media',
            'roles' => [],
            // Solo push (al celular o a la pestaña cerrada): en la campana serían demasiados.
            'channels' => ['push'],
        ],
        'delivery_assigned' => [
            'label' => 'Te asignaron un reparto',
            'severity' => 'media',
            'roles' => [],
            'channels' => ['panel', 'push'],
        ],
        'delivery_failed' => [
            'label' => 'Pedido no entregado (para reprogramar)',
            'severity' => 'media',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'delivery_arrived' => [
            'label' => 'Repartidor llegó a una entrega',
            'severity' => 'media',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'chat_waiting' => [
            'label' => 'Chats esperando sin asesor de turno',
            'severity' => 'alta',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'cash_difference' => [
            'label' => 'Caja de un repartidor con diferencia',
            'severity' => 'alta',
            'roles' => ['Supervisor'],
            'channels' => ['panel', 'push'],
        ],
        'ai_budget' => [
            'label' => 'Gasto de la IA cerca o encima del tope mensual',
            'severity' => 'alta',
            'roles' => [],
            'channels' => ['panel', 'push', 'email'],
        ],
        'system_error' => [
            'label' => 'Error del sistema',
            'severity' => 'alta',
            'roles' => [],
            'channels' => ['panel', 'push'],
        ],
        'culqi_keys_invalid' => [
            'label' => 'Llaves de Culqi inválidas',
            'severity' => 'critica',
            'roles' => [],
            'channels' => ['panel', 'push', 'email'],
        ],
    ],

    'channels' => [
        'panel' => 'Panel (campana)',
        'push' => 'Notificación push',
        'whatsapp' => 'WhatsApp a número interno',
        'email' => 'Correo',
    ],

    'severities' => ['baja', 'media', 'alta', 'critica'],
];
