<?php

namespace App\Services;

use App\Jobs\DownloadMetaMediaJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use App\Services\WhatsApp\MessageStatusService;

class WebhookService
{
    public function __construct(protected MessageStatusService $statuses) {}

    public function process(array $payload): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];

                // Estados de mensajes salientes: enviado, entregado, leído, fallido.
                foreach ($value['statuses'] ?? [] as $status) {
                    $this->statuses->apply($status);
                }

                $contacts = $value['contacts'] ?? [];

                foreach ($value['messages'] ?? [] as $message) {
                    $contactInfo = collect($contacts)->firstWhere('wa_id', $message['from'] ?? null);
                    try {
                        $this->processMessage($message, $contactInfo['profile']['name'] ?? null);
                    } catch (UniqueConstraintViolationException) {
                        // Otro proceso ya guardó este mensaje (entrega duplicada simultánea).
                    }
                }
            }
        }
    }

    protected function processMessage(array $message, ?string $profileName = null): void
    {
        $from      = $message['from'];
        $messageId = $message['id'];
        $type      = $message['type'];

        // Meta puede enviar el mismo mensaje más de una vez: se procesa solo la primera.
        if (Message::where('meta_message_id', $messageId)->exists()) {
            return;
        }

        // Buscar o crear contacto
        $contact = Contact::firstOrCreate(
            ['whatsapp_id' => $from],
            ['nombre_whatsapp' => $profileName]
        );

        if ($profileName && empty($contact->nombre_whatsapp)) {
            $contact->update(['nombre_whatsapp' => $profileName]);
        }

        // Buscar conversación abierta o crear una
        $conversation = Conversation::where('contact_id', $contact->id)
            ->where('estado', '!=', 'cerrada')
            ->first();

        $newConversation = false;
        if (!$conversation) {
            $conversation = Conversation::create([
                'contact_id' => $contact->id,
                'estado'     => 'bot',
            ]);
            $newConversation = true;
        }

        // Respuesta a mensaje citado
        $replyToMessage = null;
        if (isset($message['context']['id'])) {
            $replyToMessage = Message::where('meta_message_id', $message['context']['id'])->first();
        }

        // Datos del anuncio
        $referralData = null;
        if (isset($message['referral'])) {
            $ref = $message['referral'];
            $referralData = [
                'headline'   => $ref['headline'] ?? 'Anuncio de facebook',
                'body'       => $ref['body'] ?? '',
                'source_url' => $ref['source_url'] ?? null,
                'source_id'  => $ref['source_id'] ?? null,
                'media_type' => $ref['media_type'] ?? 'image',
                'image_url'  => $ref['image_url'] ?? ($ref['video_url'] ?? null),
            ];
        }

        $messageData = [
            'conversation_id'     => $conversation->id,
            'contact_id'          => $contact->id,
            'user_id'             => null,
            'meta_message_id'     => $messageId,
            'direccion'           => 'incoming',
            'tipo'                => $type,
            'estado'              => 'delivered',
            'reply_to_message_id' => $replyToMessage?->id,
            'referral_data'       => $referralData,
        ];

        switch ($type) {
            case 'text':
                $messageData['texto_cuerpo'] = $message['text']['body'] ?? '';
                $savedMessage = Message::create($messageData);
                break;

            case 'image':
            case 'audio':
            case 'video':
            case 'document':
            case 'sticker':
                $mediaId = $message[$type]['id'] ?? null;
                $messageData['texto_cuerpo'] = $message[$type]['caption'] ?? null;
                $savedMessage = Message::create($messageData);

                break;

            case 'location':
                $messageData['texto_cuerpo'] = $message['location']['name'] ?? 'Ubicación';
                $savedMessage = Message::create($messageData);

                $location = \App\Models\MessageLocation::create([
                    'message_id'      => $savedMessage->id,
                    'latitud'         => $message['location']['latitude'],
                    'longitud'        => $message['location']['longitude'],
                    'nombre_lugar'    => $message['location']['name'] ?? null,
                    'direccion_lugar' => $message['location']['address'] ?? null,
                ]);

                event(new \App\Events\MessageReceived([
                    'id'              => $savedMessage->id,
                    'conversation_id' => $savedMessage->conversation_id,
                    'texto_cuerpo'    => $savedMessage->texto_cuerpo,
                    'tipo'            => $savedMessage->tipo,
                    'direccion'       => $savedMessage->direccion,
                    'referral_data'   => $savedMessage->referral_data,
                    'created_at'      => $savedMessage->created_at,
                    'location'        => [
                        'latitud'         => $location->latitud,
                        'longitud'        => $location->longitud,
                        'nombre_lugar'    => $location->nombre_lugar,
                        'direccion_lugar' => $location->direccion_lugar,
                    ],
                ]));
                break;

            case 'contacts':
                $contactsList = $message['contacts'] ?? [];
                $nombres = collect($contactsList)->pluck('name')->filter()->implode(', ');
                $messageData['texto_cuerpo'] = $nombres ?: 'Contacto compartido';
                $savedMessage = Message::create($messageData);
                break;

            case 'interactive':
                $interactive = $message['interactive'] ?? [];
                if (isset($interactive['button_reply']['title'])) {
                    $messageData['texto_cuerpo'] = $interactive['button_reply']['title'];
                    $messageData['interactive_reply_id'] = mb_substr((string) ($interactive['button_reply']['id'] ?? ''), 0, 100);
                } elseif (isset($interactive['list_reply']['title'])) {
                    $messageData['texto_cuerpo'] = $interactive['list_reply']['title'];
                    $messageData['interactive_reply_id'] = mb_substr((string) ($interactive['list_reply']['id'] ?? ''), 0, 100);
                } else {
                    $messageData['texto_cuerpo'] = '[Mensaje interactivo]';
                }
                $savedMessage = Message::create($messageData);
                break;

            default:
                $messageData['texto_cuerpo'] = '[Mensaje no soportado: ' . $type . ']';
                $savedMessage = Message::create($messageData);
                Log::info("Tipo de mensaje no soportado aún: {$type}");
                break;
        }

        if (isset($savedMessage) && !in_array($type, ['image', 'audio', 'video', 'document', 'sticker', 'location'])) {
            $eventData = $savedMessage->toArray();
            $eventData['body']          = $savedMessage->texto_cuerpo;
            $eventData['from']          = $savedMessage->direccion === 'incoming' ? 'contact' : 'agent';
            $eventData['referral_data'] = $savedMessage->referral_data;
            $eventData['reply_to'] = $replyToMessage ? [
                'id'   => $replyToMessage->id,
                'body' => $replyToMessage->texto_cuerpo ?? 'Archivo',
                'from' => $replyToMessage->direccion === 'incoming' ? 'contact' : 'agent',
            ] : null;

            if ($savedMessage->texto_cuerpo) {
                preg_match_all('#\bhttps?://[^\s<>()]+(?:\([\w\d]+\)|([^[:punct:]\s]|/))#', $savedMessage->texto_cuerpo, $matches);
                $eventData['urls'] = $matches[0] ?? [];
            }
            event(new \App\Events\MessageReceived($eventData));
        }

        $contact->touch();
        // Quitar etiqueta 24H si existe, porque hubo actividad
        $tag24 = \App\Models\Tag::where('nombre', '24H')->first();
        if ($tag24) {
            $contact->tags()->detach($tag24->id);
        }
        // Etiquetado automático
        if (isset($savedMessage) && $savedMessage->texto_cuerpo) {
            $taggingService = new \App\Services\ApplyAutomaticTaggingRule();
            $tagId = $taggingService->apply($savedMessage->texto_cuerpo, 'incoming');
            if ($tagId) {
                $contact->tags()->syncWithoutDetaching([$tagId]);
            }
        }

        $contact->increment('contador_sin_leer');
        $conversation->update(['ultimo_lector_id' => null]);

        $lastAgentMessage = $conversation->lastAgentMessage;

        \App\Events\ConversationUpdated::dispatch([
            'id'                         => $conversation->id,
            'contact_name'               => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
            'whatsapp_id'                => $contact->whatsapp_id,
            'estado'                     => $conversation->estado,
            'asignado_a'                 => $conversation->user ? $conversation->user->nombre : null,
            'ultimo_agente'              => $lastAgentMessage ? $lastAgentMessage->user->nombre : null,
            'ultimo_mensaje_agente_hace' => $lastAgentMessage ? $lastAgentMessage->created_at->diffForHumans() : null,
            'last_message'               => 'Cliente: ' . ($savedMessage->texto_cuerpo ?? 'Archivo'),
            'last_time'                  => $savedMessage->created_at->diffForHumans(),
            'unread_count'               => $contact->contador_sin_leer,
            'ultimo_lector_id'           => null,
            'tags'                       => $contact->tags->map(fn($t) => [
                'id'        => $t->id,
                'nombre'    => $t->nombre,
                'color_hex' => $t->color_hex,
            ]),
        ]);

        // Flujos visuales: reanudan esperas o arrancan por palabra clave, anuncio, etc.
        // Si un flujo se hace cargo del mensaje, la IA no lo responde.
        $handledByFlow = app(\App\Services\Flows\FlowTriggers::class)->incomingMessage($savedMessage, $newConversation);

        // Los archivos se descargan siempre; la IA responde (si está a cargo)
        // tras unos segundos de espera para agrupar mensajes seguidos.
        $jobs = [];
        if (in_array($type, ['image', 'audio', 'video', 'document', 'sticker']) && !empty($mediaId)) {
            $jobs[] = new DownloadMetaMediaJob($savedMessage->id, $mediaId, $type);
        }
        if ($conversation->estado === 'bot' && ! $handledByFlow) {
            $jobs[] = (new \App\Jobs\ProcessAiResponseJob($conversation->id, $savedMessage->id))
                ->delay(now()->addSeconds(\App\Models\AiSetting::current()->debounce_seconds));
        }
        if (count($jobs) > 1) {
            \Illuminate\Support\Facades\Bus::chain($jobs)->dispatch();
        } elseif ($jobs) {
            dispatch($jobs[0]);
        }
    }
}