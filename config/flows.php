<?php

/*
|--------------------------------------------------------------------------
| Flujos visuales
|--------------------------------------------------------------------------
| Límites de seguridad del motor: cortan bucles y envíos masivos accidentales.
*/

return [
    'limits' => [
        // Nodos que puede recorrer una ejecución en total.
        'max_steps_per_run' => 300,
        // Veces que se puede pasar por el mismo nodo sin una espera de por medio.
        'max_node_visits' => 3,
        // Mensajes que puede enviar una misma ejecución.
        'max_messages_per_run' => 15,
        // Mensajes de flujos por conversación en una hora (todas las ejecuciones).
        'max_messages_per_conversation_hour' => 25,
        // Ejecuciones que se pueden iniciar por conversación en una hora.
        'max_runs_per_conversation_hour' => 20,
        // Un flujo que dispara otro (por ejemplo, al etiquetar) hasta esta profundidad.
        'max_trigger_depth' => 3,
        // Contactos por envío programado.
        'max_scheduled_audience' => 1000,
        'max_nodes' => 200,
    ],

    'timezone' => 'America/Lima',

    'order_statuses' => [
        'pendiente_pago' => 'Pendiente de pago',
        'pago_revision' => 'Pago por validar',
        'aprobado_delivery' => 'Aprobado para delivery',
        'en_ruta' => 'En ruta',
        'entregado' => 'Entregado',
        'no_entregado' => 'No entregado',
        'cancelado' => 'Cancelado',
    ],

    'conversation_statuses' => [
        'bot' => 'Atiende la IA',
        'humano' => 'Atiende un asesor',
        'pendiente' => 'Pendiente',
        'cerrada' => 'Cerrada',
    ],
];
