<?php

namespace App\Services\Flows;

/**
 * Tipos de nodo del editor: nombre, grupo y salidas de cada uno.
 */
class NodeCatalog
{
    public const TRIGGERS = [
        'message_received' => 'Mensaje entrante',
        'keyword' => 'Palabra clave',
        'conversation_started' => 'Nueva conversación',
        'tag_added' => 'Etiqueta agregada',
        'inactivity' => 'Cliente inactivo',
        'order_status' => 'Cambio de estado de pedido',
        'payment_received' => 'Pago recibido',
        'scheduled' => 'Programado',
        'ad_referral' => 'Llega desde un anuncio',
    ];

    public const TYPES = [
        'trigger' => ['label' => 'Disparador', 'group' => 'trigger'],
        'send_text' => ['label' => 'Enviar texto', 'group' => 'action'],
        'send_template' => ['label' => 'Enviar plantilla', 'group' => 'action'],
        'send_media' => ['label' => 'Enviar imagen o documento', 'group' => 'action'],
        'send_buttons' => ['label' => 'Botones', 'group' => 'action'],
        'send_list' => ['label' => 'Lista de opciones', 'group' => 'action'],
        'ai_reply' => ['label' => 'Respuesta con IA', 'group' => 'action'],
        'wait' => ['label' => 'Esperar', 'group' => 'action'],
        'add_tag' => ['label' => 'Agregar etiqueta', 'group' => 'action'],
        'remove_tag' => ['label' => 'Quitar etiqueta', 'group' => 'action'],
        'assign_agent' => ['label' => 'Asignar asesor', 'group' => 'action'],
        'set_status' => ['label' => 'Cambiar estado', 'group' => 'action'],
        'create_alert' => ['label' => 'Crear alerta', 'group' => 'action'],
        'payment_link' => ['label' => 'Link de pago', 'group' => 'action'],
        'http_request' => ['label' => 'Llamada HTTP', 'group' => 'action'],
        'condition' => ['label' => 'Condición si / no', 'group' => 'logic'],
        'switch' => ['label' => 'Varias rutas', 'group' => 'logic'],
        'set_variable' => ['label' => 'Guardar variable', 'group' => 'logic'],
        'business_hours' => ['label' => 'Horario de atención', 'group' => 'logic'],
    ];

    /** Nodos que detienen la ejecución hasta una respuesta o un tiempo. */
    public const WAITING = ['wait', 'send_buttons', 'send_list'];

    public static function exists(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    public static function label(array $node): string
    {
        $custom = trim((string) ($node['data']['label'] ?? ''));

        return $custom !== '' ? $custom : (self::TYPES[$node['type'] ?? '']['label'] ?? ($node['type'] ?? 'Nodo'));
    }

    /**
     * Salidas posibles de un nodo (los "sourceHandle" de sus conexiones).
     *
     * @return list<string>
     */
    public static function outputs(array $node): array
    {
        $data = $node['data'] ?? [];

        return match ($node['type'] ?? null) {
            'send_buttons' => [...self::ids($data['buttons'] ?? []), 'other', 'timeout'],
            'send_list' => [...self::ids($data['rows'] ?? []), 'other', 'timeout'],
            'wait' => ($data['mode'] ?? 'duration') === 'reply' ? ['reply', 'timeout'] : ['next'],
            'condition' => ['yes', 'no'],
            'switch' => [...self::ids($data['cases'] ?? []), 'default'],
            'business_hours' => ['open', 'closed'],
            'http_request', 'payment_link' => ['next', 'error'],
            default => ['next'],
        };
    }

    private static function ids(array $items): array
    {
        return array_values(array_filter(array_map(fn ($i) => is_array($i) ? (string) ($i['id'] ?? '') : '', $items)));
    }
}
