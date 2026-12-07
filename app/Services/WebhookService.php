<?php

namespace App\Services;

use App\Jobs\DownloadMetaMediaJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MetaPage;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppGroup;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use App\Services\WhatsApp\MessageStatusService;

class WebhookService
{
    public function __construct(protected MessageStatusService $statuses) {}

    public function process(array $payload): void
    {
        if (in_array($payload['object'] ?? null, ['page', 'instagram'], true)) {
            $this->processMessenger($payload);

            return;
        }

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];

                // Estados de mensajes salientes: enviado, entregado, leído, fallido.
                foreach ($value['statuses'] ?? [] as $status) {
                    $this->statuses->apply($status);
                }

                $contacts = $value['contacts'] ?? [];
                // Número del negocio que recibió el mensaje (con varias líneas, cada una tiene el suyo).
                $line = WhatsAppAccount::byPhoneNumberId($value['metadata']['phone_number_id'] ?? null);

                // Grupos: creación, quién entra o sale, solicitudes, cambios y suspensiones.
                if (! empty($value['groups'])) {
                    app(\App\Services\WhatsApp\GroupEvents::class)->apply($value['groups'], $line);
                }

                foreach ($value['messages'] ?? [] as $message) {
                    $contactInfo = collect($contacts)->firstWhere('wa_id', $message['from'] ?? null);
                    try {
                        $this->processMessage($message, $contactInfo['profile']['name'] ?? null, $line);
                    } catch (UniqueConstraintViolationException) {
                        // Otro proceso ya guardó este mensaje (entrega duplicada simultánea).
                    }
                }
            }
        }
    }

    /**
     * Messenger e Instagram: cada evento se convierte al formato de WhatsApp y
     * sigue el mismo camino (contacto, chat, IA, flujos, etiquetas, avisos).
     */
    protected function processMessenger(array $payload): void
    {
        $object = $payload['object'];
        $channel = $object === 'instagram' ? 'instagram' : 'messenger';

        foreach ($payload['entry'] ?? [] as $entry) {
            $page = MetaPage::forEvent($object, isset($entry['id']) ? (string) $entry['id'] : null);
            if (! $page) {
                Log::info('Evento de Meta para una página o cuenta no conectada', ['object' => $object, 'id' => $entry['id'] ?? null]);

                continue;
            }
            $page->forceFill(['last_webhook_at' => now()])->saveQuietly();

            foreach ($entry['messaging'] ?? [] as $event) {
                $normalized = self::normalizeMessengerEvent($event, $channel);
                if (! $normalized) {
                    continue;
                }
                try {
                    $this->processMessage($normalized, null, null, $channel, $page);
                } catch (UniqueConstraintViolationException) {
                    // Entrega duplicada simultánea.
                }
            }
        }
    }

    /**
     * Evento de Messenger o Instagram con la forma de un mensaje de WhatsApp.
     * Devuelve null para ecos de nuestros propios envíos, lecturas y entregas.
     */
    public static function normalizeMessengerEvent(array $event, string $channel): ?array
    {
        $sender = (string) ($event['sender']['id'] ?? '');
        if ($sender === '') {
            return null;
        }
        $from = ($channel === 'instagram' ? 'ig:' : 'fb:').$sender;
        $base = ['from' => $from];

        if (isset($event['postback'])) {
            $title = (string) ($event['postback']['title'] ?? $event['postback']['payload'] ?? '');

            return $base + [
                'id' => (string) ($event['postback']['mid'] ?? 'pb.'.$sender.'.'.($event['timestamp'] ?? microtime(true))),
                'type' => 'interactive',
                'interactive' => ['button_reply' => ['title' => $title, 'id' => (string) ($event['postback']['payload'] ?? '')]],
            ];
        }

        $message = $event['message'] ?? null;
        if (! is_array($message) || ! empty($message['is_echo']) || ! empty($message['is_deleted']) || empty($message['mid'])) {
            return null;
        }
        $base['id'] = (string) $message['mid'];
        if (isset($message['reply_to']['mid'])) {
            $base['context'] = ['id' => (string) $message['reply_to']['mid']];
        }

        if (isset($message['quick_reply']['payload'])) {
            return $base + ['type' => 'interactive', 'interactive' => ['button_reply' => [
                'title' => (string) ($message['text'] ?? $message['quick_reply']['payload']), 'id' => (string) $message['quick_reply']['payload'],
            ]]];
        }

        $attachment = $message['attachments'][0] ?? null;
        if ($attachment) {
            $url = $attachment['payload']['url'] ?? null;
            $type = match ($attachment['type'] ?? '') {
                'image' => ! empty($attachment['payload']['sticker_id']) ? 'sticker' : 'image',
                'video', 'ig_reel', 'reel' => 'video',
                'audio' => 'audio',
                'file' => 'document',
                'location' => 'location',
                default => null,
            };
            if ($type === 'location' && isset($attachment['payload']['coordinates'])) {
                return $base + ['type' => 'location', 'location' => [
                    'latitude' => $attachment['payload']['coordinates']['lat'] ?? null,
                    'longitude' => $attachment['payload']['coordinates']['long'] ?? null,
                    'name' => $attachment['title'] ?? 'Ubicación',
                ]];
            }
            if ($type && $url) {
                // El «id» del archivo es su URL: DownloadMetaMediaJob lo descarga directo.
                return $base + ['type' => $type, $type => ['id' => $url, 'caption' => $message['text'] ?? null]];
            }
            if (! isset($message['text'])) {
                return $base + ['type' => 'unsupported_'.($attachment['type'] ?? 'adjunto')];
            }
        }

        return $base + ['type' => 'text', 'text' => ['body' => (string) ($message['text'] ?? '')]];
    }

    /**
     * Mensaje recibido en un número personal (Evolution), ya convertido al formato
     * de Meta por PersonalInbox. Lo atiende el equipo: sin IA, flujos ni respuestas automáticas.
     */
    public function processPersonal(\App\Models\PersonalAccount $personal, array $message, ?string $profileName = null): void
    {
        $this->processMessage($message, $profileName, null, 'whatsapp', null, $personal);
    }

    protected function processMessage(array $message, ?string $profileName = null, ?WhatsAppAccount $line = null, string $channel = 'whatsapp', ?MetaPage $page = null, ?\App\Models\PersonalAccount $personal = null): void
    {
        $from      = $message['from'];
        $messageId = $message['id'];
        $type      = $message['type'];

        // Meta puede enviar el mismo mensaje más de una vez: se procesa solo la primera.
        if (Message::where('meta_message_id', $messageId)->exists()) {
            return;
        }

        // Mensaje dentro de un grupo: el chat es el del grupo y se guarda quién escribió.
        $group = null;
        if (! empty($message['group_id'])) {
            $group = WhatsAppGroup::firstOrCreate(
                ['group_id' => (string) $message['group_id']],
                ['whatsapp_account_id' => $line?->id, 'subject' => 'Grupo', 'status' => 'active'],
            );
            $contact = $group->ensureContact();
            if ($profileName && $from && ! $group->participantName($from)) {
                $group->addParticipants([['wa_id' => $from, 'name' => $profileName]]);
                $group->save();
            }
        } else {
            // Buscar o crear contacto
            $contact = Contact::firstOrCreate(
                ['whatsapp_id' => $from],
                ['nombre_whatsapp' => $profileName, 'channel' => $channel]
            );
            if ($page && $contact->wasRecentlyCreated) {
                // Messenger e Instagram no mandan el nombre en el aviso: se pide aparte.
                \App\Jobs\FetchChannelProfileJob::dispatch($contact->id, $page->id);
            }

            if ($profileName && empty($contact->nombre_whatsapp)) {
                $contact->update(['nombre_whatsapp' => $profileName]);
            }
        }

        // Buscar conversación abierta o crear una
        $conversation = Conversation::where('contact_id', $contact->id)
            ->where('estado', '!=', 'cerrada')
            ->first();

        $newConversation = false;
        if (!$conversation) {
            $conversation = Conversation::create([
                'contact_id'          => $contact->id,
                // En un grupo o un número personal la IA y los flujos no responden: lo atiende el equipo.
                'estado'              => ($group || $personal) ? 'humano' : 'bot',
                'whatsapp_account_id' => $line?->id ?? $group?->whatsapp_account_id,
                'personal_account_id' => $personal?->id,
                'meta_page_id'        => $page?->id,
            ]);
            $newConversation = true;
        } elseif ($line && $conversation->whatsapp_account_id !== $line->id) {
            // El cliente escribió a otra línea: se le responde por esa (su ventana de 24 h es la de esa línea).
            $conversation->forceFill(['whatsapp_account_id' => $line->id])->saveQuietly();
        } elseif ($page && $conversation->meta_page_id !== $page->id) {
            $conversation->forceFill(['meta_page_id' => $page->id])->saveQuietly();
        }
        // Igual con los números personales: se responde por donde escribió el cliente la última vez.
        if (! $newConversation && (int) $conversation->personal_account_id !== (int) $personal?->id && ! $page && ! $group) {
            $conversation->forceFill(['personal_account_id' => $personal?->id])->saveQuietly();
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
            'sender_wa_id'        => $group ? mb_substr((string) $from, 0, 32) : null,
            'sender_name'         => $group ? ($profileName ?? $group->participantName($from)) : null,
            'whatsapp_account_id' => $line?->id,
            'personal_account_id' => $personal?->id,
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
                // Meta manda name.formatted_name; los números personales, el nombre directo.
                $nombres = collect($contactsList)->map(fn ($c) => is_array($c['name'] ?? null) ? ($c['name']['formatted_name'] ?? null) : ($c['name'] ?? null))->filter()->implode(', ');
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


        \App\Support\ConversationPresenter::broadcast($conversation, $savedMessage);

        // Flujos visuales: reanudan esperas o arrancan por palabra clave, anuncio, etc.
        // Si un flujo se hace cargo del mensaje, la IA no lo responde.
        // BAJA / ALTA y la nota de la encuesta las atiende el sistema; si no, flujos e IA.
        $handledBySystem = $group !== null || $personal !== null || isset($savedMessage) && app(\App\Services\Messaging\CustomerReplies::class)->handle($savedMessage, $conversation);
        $handledByFlow = $handledBySystem || app(\App\Services\Flows\FlowTriggers::class)->incomingMessage($savedMessage, $newConversation);

        // Los archivos se descargan siempre; la IA responde (si está a cargo)
        // tras unos segundos de espera para agrupar mensajes seguidos.
        $jobs = [];
        if (in_array($type, ['image', 'audio', 'video', 'document', 'sticker']) && !empty($mediaId)) {
            $jobs[] = $personal
                ? new \App\Jobs\DownloadPersonalMediaJob($savedMessage->id, $personal->id, $mediaId)
                : new DownloadMetaMediaJob($savedMessage->id, $mediaId, $type);
        }
        if ($conversation->estado === 'bot' && ! $handledByFlow && ! $group && ! $personal) {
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