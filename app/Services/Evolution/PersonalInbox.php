<?php

namespace App\Services\Evolution;

use App\Events\MessageSent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PersonalAccount;
use App\Models\PersonalMessage;
use App\Services\WebhookService;
use App\Support\ConversationPresenter;
use App\Support\MessagePresenter;

/**
 * Mensajes de un número personal (Evolution) hacia la bandeja de chats.
 *
 * - Lo que escribe un cliente entra como un mensaje más, por el mismo camino que
 *   los de la línea oficial (WebhookService), pero sin IA ni flujos.
 * - Lo que se escribe desde el propio teléfono también se guarda, para que el
 *   historial del chat esté completo. Lo enviado desde el panel ya existe y se omite.
 * - Grupos, estados y canales no entran a la bandeja.
 */
class PersonalInbox
{
    public function __construct(protected WebhookService $webhooks) {}

    /** @param  list<array>  $items  data de MESSAGES_UPSERT */
    public function receive(PersonalAccount $account, array $items): void
    {
        foreach ($items as $item) {
            if (is_array($item)) {
                $this->one($account, $item);
            }
        }
    }

    protected function one(PersonalAccount $account, array $item): void
    {
        $key = $item['key'] ?? [];
        $id = (string) ($key['id'] ?? '');
        $phone = self::phoneFrom($key);
        if ($id === '' || ! $phone) {
            return;
        }

        $base64 = $item['message']['base64'] ?? null;
        $message = self::normalize($item['message'] ?? [], $id, $phone, $item['messageTimestamp'] ?? null);
        if (! $message) {
            return;
        }
        $isMedia = in_array($message['type'], ['image', 'audio', 'video', 'document', 'sticker'], true);
        if ($isMedia) {
            // Para pedir el archivo a Evolution hace falta el mensaje completo (lleva las llaves de cifrado).
            \App\Jobs\DownloadPersonalMediaJob::rememberRaw($id, $item);
        }

        if (! empty($key['fromMe'])) {
            $this->fromPhone($account, $message, $id);
        } else {
            $name = isset($item['pushName']) && $item['pushName'] !== '' ? mb_substr((string) $item['pushName'], 0, 100) : null;
            $this->webhooks->processPersonal($account, $message, $name);
        }

        // Si el aviso ya trae el archivo, se guarda ahora (sin esperar a la cola).
        if ($isMedia && is_string($base64) && $base64 !== '' && ($saved = Message::where('meta_message_id', 'evo:'.$id)->first())) {
            $node = $message[$message['type']] ?? [];
            \App\Jobs\DownloadPersonalMediaJob::store($saved, $base64, $node['mime_type'] ?? ($item['message']['mimetype'] ?? null), $node['filename'] ?? null);
        }
    }

    /** Escrito desde el teléfono (WhatsApp o WhatsApp Web), no desde el panel. */
    protected function fromPhone(PersonalAccount $account, array $message, string $id): void
    {
        $sentFromPanel = PersonalMessage::where('personal_account_id', $account->id)
            ->where(fn ($q) => $q->where('evolution_message_id', $id)
                // El aviso puede llegar antes de que el envío guarde su id.
                ->orWhere(fn ($q) => $q->where('status', 'sending')->whereIn('remote_jid', [$message['from'], $message['from'].'@s.whatsapp.net'])))
            ->exists();
        if ($sentFromPanel || Message::where('meta_message_id', 'evo:'.$id)->exists()) {
            return;
        }

        // También los chats que se empiezan desde el teléfono: la bandeja tiene todos los del número.
        [$contact, $conversation] = PersonalHistory::chatFor($account, $message['from'], null);

        $saved = Message::create([
            'conversation_id' => $conversation->id,
            'contact_id' => $contact->id,
            'personal_account_id' => $account->id,
            'meta_message_id' => 'evo:'.$id,
            'direccion' => 'outgoing',
            'origin' => 'phone',
            'tipo' => $message['type'] === 'text' ? 'text' : $message['type'],
            'estado' => 'sent',
            'sent_at' => now(),
            'texto_cuerpo' => match ($message['type']) {
                'text' => $message['text']['body'] ?? '',
                'location' => $message['location']['name'] ?? self::label('location'),
                'contacts' => collect($message['contacts'] ?? [])->pluck('name')->filter()->implode(', ') ?: 'Contacto compartido',
                default => $message[$message['type']]['caption'] ?? null,
            },
        ]);
        rescue(fn () => MessageSent::dispatch(MessagePresenter::toArray($saved)), report: false);
        ConversationPresenter::broadcast($conversation, $saved);

        // Foto, audio o archivo enviado desde el celular: también se guarda para verlo en el chat.
        if (in_array($message['type'], ['image', 'audio', 'video', 'document', 'sticker'], true)) {
            \App\Jobs\DownloadPersonalMediaJob::dispatch($saved->id, $account->id, $id)->delay(now()->addSeconds(3));
        }
    }

    /** Número del cliente. Los chats nuevos de WhatsApp pueden venir como «…@lid» con el número aparte. */
    public static function phoneFrom(array $key): ?string
    {
        $jid = (string) ($key['remoteJid'] ?? '');
        if (str_ends_with($jid, '@lid')) {
            $jid = (string) ($key['remoteJidAlt'] ?? $key['senderPn'] ?? '');
        }
        if (! str_ends_with($jid, '@s.whatsapp.net')) {
            return null; // grupos (@g.us), estados, canales (@newsletter)
        }
        $digits = preg_replace('/\D+/', '', strstr($jid, '@', true));

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * Mensaje de Evolution (Baileys) → formato de Meta que entiende WebhookService.
     * Los archivos llevan como id el del mensaje: DownloadPersonalMediaJob lo pide a Evolution.
     */
    public static function normalize(array $m, string $id, string $phone, mixed $timestamp = null): ?array
    {
        // Mensajes temporales o «ver una vez» envuelven al real.
        foreach (['ephemeralMessage', 'viewOnceMessage', 'viewOnceMessageV2', 'documentWithCaptionMessage'] as $wrap) {
            if (isset($m[$wrap]['message']) && is_array($m[$wrap]['message'])) {
                $m = $m[$wrap]['message'];
            }
        }
        $base = ['from' => $phone, 'id' => 'evo:'.$id, 'timestamp' => $timestamp];
        $media = fn (string $type, array $node) => $base + ['type' => $type, $type => array_filter([
            'id' => $id,
            'caption' => $node['caption'] ?? null,
            'mime_type' => $node['mimetype'] ?? null,
            'filename' => $node['fileName'] ?? null,
        ], fn ($v) => $v !== null)];

        return match (true) {
            isset($m['conversation']) => $base + ['type' => 'text', 'text' => ['body' => (string) $m['conversation']]],
            isset($m['extendedTextMessage']) => $base + ['type' => 'text', 'text' => ['body' => (string) ($m['extendedTextMessage']['text'] ?? '')]],
            isset($m['imageMessage']) => $media('image', $m['imageMessage']),
            isset($m['videoMessage']) => $media('video', $m['videoMessage']),
            isset($m['audioMessage']) => $media('audio', $m['audioMessage']),
            isset($m['documentMessage']) => $media('document', $m['documentMessage']),
            isset($m['stickerMessage']) => $media('sticker', $m['stickerMessage']),
            isset($m['locationMessage']) => $base + ['type' => 'location', 'location' => [
                'latitude' => $m['locationMessage']['degreesLatitude'] ?? null,
                'longitude' => $m['locationMessage']['degreesLongitude'] ?? null,
                'name' => $m['locationMessage']['name'] ?? null,
                'address' => $m['locationMessage']['address'] ?? null,
            ]],
            isset($m['contactMessage']) => $base + ['type' => 'contacts', 'contacts' => [['name' => (string) ($m['contactMessage']['displayName'] ?? 'Contacto')]]],
            isset($m['buttonsResponseMessage']) => $base + ['type' => 'text', 'text' => ['body' => (string) ($m['buttonsResponseMessage']['selectedDisplayText'] ?? '')]],
            isset($m['listResponseMessage']) => $base + ['type' => 'text', 'text' => ['body' => (string) ($m['listResponseMessage']['title'] ?? '')]],
            // Reacciones, ediciones, mensajes borrados y avisos del sistema no son mensajes del chat.
            default => null,
        };
    }

    public static function label(string $type): string
    {
        return match ($type) {
            'image' => '📷 Foto', 'video' => '🎬 Video', 'audio' => '🎤 Audio', 'document' => '📄 Documento',
            'location' => '📍 Ubicación', 'sticker' => 'Sticker', default => 'Mensaje',
        };
    }
}
