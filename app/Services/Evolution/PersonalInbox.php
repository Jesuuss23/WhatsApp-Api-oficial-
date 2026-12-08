<?php

namespace App\Services\Evolution;

use App\Events\MessageSent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PersonalAccount;
use App\Models\PersonalMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        $phone = self::phoneFrom($key, $item);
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

        // El contacto pudo crearse recién: se guarda su «@lid» para reconocer sus próximos avisos.
        if ($lid = self::lidFrom($key)) {
            self::isLid($phone)
                ? Contact::where('whatsapp_id', $phone)->whereNull('whatsapp_lid')->update(['whatsapp_lid' => $lid])
                : self::rememberLid($phone, $lid);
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

    /** Campos donde Evolution (según la versión) manda el número real cuando el chat viene como «@lid». */
    protected const PHONE_FIELDS = ['remoteJidAlt', 'senderPn', 'participantPn', 'participantAlt', 'previousRemoteJid'];

    /**
     * A quién pertenece el chat: el número del cliente o, si WhatsApp solo dio su
     * id anónimo («…@lid»), ese id. El número llega aparte (remoteJidAlt o senderPn,
     * en la llave o en el mensaje); si no, se usa el ya visto con ese id. Si tampoco
     * se conoce, el chat queda con el «@lid» (se le puede responder igual) y se pasa
     * al número en cuanto aparezca.
     */
    public static function phoneFrom(array $key, array $item = []): ?string
    {
        $jid = (string) ($key['remoteJid'] ?? '');
        if (str_ends_with($jid, '@g.us') || str_ends_with($jid, '@newsletter') || str_ends_with($jid, '@broadcast')) {
            return null; // grupos, canales y estados no entran a la bandeja
        }

        $phone = self::digits($jid);
        $lid = self::lidFrom($key);
        if (! $phone) {
            foreach (self::PHONE_FIELDS as $field) {
                $phone = self::digits($key[$field] ?? null) ?? self::digits($item[$field] ?? null);
                if ($phone) {
                    break;
                }
            }
        }

        if ($phone && $lid) {
            self::rememberLid($phone, $lid);
        }
        if (! $phone && $lid) {
            $phone = rescue(fn () => Contact::where('whatsapp_lid', $lid)->where('whatsapp_id', 'not like', '%@lid')->value('whatsapp_id'), report: false) ?: $lid;
        }

        return $phone ?: null;
    }

    public static function isLid(?string $value): bool
    {
        return is_string($value) && str_ends_with($value, '@lid');
    }

    /**
     * Se recuerda la pareja «@lid» ↔ número. Si el cliente ya tenía un chat abierto
     * solo con su «@lid», pasa a su número: un solo contacto, con todo su historial.
     */
    public static function rememberLid(string $phone, string $lid): void
    {
        rescue(fn () => DB::transaction(function () use ($phone, $lid) {
            $anonymous = Contact::where('whatsapp_id', $lid)->lockForUpdate()->first();
            $contact = Contact::where('whatsapp_id', $phone)->first();

            if ($anonymous && ! $contact) {
                $anonymous->update(['whatsapp_id' => $phone, 'whatsapp_lid' => $lid]);

                return;
            }
            if ($contact && $contact->whatsapp_lid !== $lid) {
                $contact->update(['whatsapp_lid' => $lid]);
            }
            if ($anonymous && $contact) {
                self::merge($anonymous, $contact);
            }
        }), report: false);
    }

    /** Junta el contacto anónimo («@lid») con el del número: chats, mensajes, notas, pedidos y etiquetas. */
    protected static function merge(Contact $from, Contact $into): void
    {
        foreach (Conversation::where('contact_id', $from->id)->get() as $conversation) {
            $target = $conversation->estado !== 'cerrada' ? Conversation::openFor($into->id, $conversation->personal_account_id) : null;
            if ($target && $target->id !== $conversation->id) {
                Message::where('conversation_id', $conversation->id)->update(['conversation_id' => $target->id, 'contact_id' => $into->id]);
                $target->forceFill([
                    'unread_count' => (int) $target->unread_count + (int) $conversation->unread_count,
                    'updated_at' => max($target->updated_at, $conversation->updated_at),
                ])->saveQuietly();
                $conversation->delete();
            } else {
                $conversation->forceFill(['contact_id' => $into->id])->saveQuietly();
                Message::where('conversation_id', $conversation->id)->update(['contact_id' => $into->id]);
            }
        }
        foreach (['contact_notes', 'orders'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('contact_id', $from->id)->update(['contact_id' => $into->id]);
            }
        }
        $into->tags()->syncWithoutDetaching($from->tags()->pluck('tags.id')->all());
        $into->forceFill([
            'contador_sin_leer' => (int) $into->contador_sin_leer + (int) $from->contador_sin_leer,
            'nombre_whatsapp' => $into->nombre_whatsapp ?: $from->nombre_whatsapp,
        ])->save();
        $from->delete();
    }

    /** Id anónimo del cliente («123…@lid»), venga en remoteJid o en remoteJidAlt. */
    public static function lidFrom(array $key): ?string
    {
        foreach (['remoteJid', 'remoteJidAlt', 'senderLid'] as $field) {
            $value = (string) ($key[$field] ?? '');
            if (str_ends_with($value, '@lid')) {
                return mb_substr($value, 0, 40);
            }
        }

        return null;
    }

    /** «51987654321@s.whatsapp.net», «51987654321:12@s.whatsapp.net» o solo dígitos → número. */
    protected static function digits(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (str_contains($value, '@') && ! str_ends_with($value, '@s.whatsapp.net') && ! str_ends_with($value, '@c.us')) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', explode(':', strstr($value.'@', '@', true))[0]);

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
