<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Carbon\Carbon;

class MessageReceived implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    // Asegura que el evento se emita solo después de confirmar la transacción en BD
    public $afterCommit = true;

    // Datos planos del mensaje (array asociativo)
    public $message;

    /**
     * Constructor: recibe un array con los datos del mensaje.
     */
    public function __construct(array $message)
    {
        $this->message = $message;
    }

    /**
     * Canal al que se transmitirá (coincide con el ID de la conversación).
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('conversation.' . $this->message['conversation_id']),
        ];
    }

    /**
     * Nombre del evento que escucha tu frontend (Echo).
     */
    public function broadcastAs(): string
    {
        return 'message.received';
    }

    /**
     * Datos exactos que se enviarán a través de Soketi al navegador.
     * Transforma el array interno en el formato que espera tu componente Vue.
     */
    public function broadcastWith(): array
    {
        $data = $this->message;

        $createdAt = isset($data['created_at']) ? Carbon::parse($data['created_at']) : null;
        $fallbackAt = $createdAt ?? now();

        // Determinar si el mensaje es entrante o saliente
        $direction = $data['direccion'] ?? ($data['from'] === 'agent' ? 'outgoing' : 'incoming');
        $from = $direction === 'incoming' ? 'contact' : 'agent';

        // Construir el campo 'attachment' si existe información de adjunto
        $attachment = null;
        if (!empty($data['attachment'])) {
            // Viene del job con la estructura completa
            $attachment = [
                'url'       => $data['attachment']['url'] ?? null,
                'mime_type' => $data['attachment']['mime_type'] ?? null,
                'ruta'      => $data['attachment']['ruta'] ?? null,
            ];
        } elseif (($data['tipo'] ?? 'text') !== 'text' && ($data['tipo'] ?? 'text') !== 'location') {
            // Intentar construir desde campos sueltos (por si acaso)
            $attachment = [
                'url'       => $data['url_adjunto'] ?? $data['ruta_archivo'] ?? null,
                'mime_type' => $data['mime_type'] ?? null,
                'ruta'      => $data['ruta_archivo'] ?? null,
            ];
        }

        // Construir el campo 'location' si existe
        $location = $data['location'] ?? null;
        // Si no viene como subarray, tomar campos sueltos
        if (!$location && isset($data['latitud'])) {
            $location = [
                'latitud'      => $data['latitud'] ?? null,
                'longitud'     => $data['longitud'] ?? null,
                'nombre_lugar' => $data['nombre_lugar'] ?? null,
            ];
        }

        return [
            'id'              => $data['id'] ?? null,
            'conversation_id' => $data['conversation_id'] ?? null,
            'body'            => $data['texto_cuerpo'] ?? $data['body'] ?? '',
            'tipo'            => $data['tipo'] ?? 'text',
            'from'            => $from,
            'time'            => $data['time'] ?? $fallbackAt->format('H:i'),
            'date'            => $data['date'] ?? $fallbackAt->format('Y-m-d'),
            'date_label'      => $data['date_label'] ?? $fallbackAt->format('d/m/Y'),
            'attachment'      => $attachment,
            'location'        => $location,
            'reply_to'        => $data['reply_to'] ?? null,
            'referral_data'   => $data['referral_data'] ?? null, 
        ];
    }
}