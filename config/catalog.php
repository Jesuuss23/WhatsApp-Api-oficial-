<?php

return [
    // Si el otro sistema está en la misma red que este servidor (IP privada),
    // actívalo. Por defecto se bloquean direcciones internas.
    'allow_private_hosts' => (bool) env('CATALOG_ALLOW_PRIVATE_HOSTS', false),

    'timeout' => (int) env('CATALOG_TIMEOUT', 20),

    // Límites para que un endpoint mal hecho no tumbe el sistema.
    'max_pages' => 50,
    'max_items' => 5000,
    'max_bytes' => 10 * 1024 * 1024,

    // Si más de esta fracción de productos viene con errores, la sincronización
    // se descarta y se mantiene el último catálogo bueno.
    'max_invalid_ratio' => 0.5,

    // Fuentes de información para la IA.
    'info' => [
        'timeout' => 8,
        'max_calls_per_turn' => 3,
        'max_calls_per_conversation_hour' => 30,
    ],
];
