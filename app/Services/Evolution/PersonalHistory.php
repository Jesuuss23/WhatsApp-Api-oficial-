<?php

namespace App\Services\Evolution;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageLocation;
use App\Models\PersonalAccount;
use Illuminate\Support\Carbon;

/**
 * Historial de un número personal (Evolution) hacia la bandeja de chats.
 *
 * Trae los chats recientes que Evolution tiene guardados y sus últimos mensajes,
 * recibidos y enviados. Lo importado no cuenta como «sin leer», no avisa a nadie
 * y no pasa por IA ni flujos: es solo el historial para tener contexto.
 */
class PersonalHistory
{
    /** Chats recientes que se traen en cada importación. */
    public const CHATS = 80;

    /** Mensajes por chat. */
    public const PER_CHAT = 40;

    public function __construct(protected EvolutionClient $client) {}

    /**
     * Pide a Evolution los chats recientes y sus mensajes.
     *
     * @return array{chats: int, messages: int}
     */
    public function import(PersonalAccount $account, int $chats = self::CHATS, int $perChat = self::PER_CHAT): array
    {
        $list = collect($this->client->chats($account))
            ->filter(fn ($c) => preg_match('/@(s\.whatsapp\.net|lid)$/', (string) ($c['remoteJid'] ?? '')))
            ->sortByDesc(fn ($c) => (string) ($c['updatedAt'] ?? ''))
            ->take($chats);

        $total = ['chats' => 0, 'messages' => 0];
        foreach ($list as $chat) {
            try {
                $records = $this->client->messages($account, (string) $chat['remoteJid'], $perChat);
            } catch (EvolutionException) {
                continue;
            }
            $saved = $this->store($account, $records, isset($chat['pushName']) ? (string) $chat['pushName'] : null);
            if ($saved > 0) {
                $total['chats']++;
                $total['messages'] += $saved;
            }
        }
        $account->forceFill(['history_imported_at' => now()])->saveQuietly();

        return $total;
    }

    /**
     * Guarda mensajes en formato de Evolution (findMessages o MESSAGES_SET). Omite los que ya están.
     *
     * @param  list<array>  $records
     */
    public function store(PersonalAccount $account, array $records, ?string $chatName = null): int
    {
        $saved = 0;
        $latest = [];

        // Del más viejo al más nuevo, para que el chat quede en orden.
        usort($records, fn ($a, $b) => (int) ($a['messageTimestamp'] ?? 0) <=> (int) ($b['messageTimestamp'] ?? 0));

        Message::withoutTouching(function () use ($account, $records, $chatName, &$saved, &$latest) {
            foreach ($records as $record) {
                $key = (array) ($record['key'] ?? []);
                $id = (string) ($key['id'] ?? '');
                $phone = PersonalInbox::phoneFrom($key);
                if ($id === '' || ! $phone || Message::where('meta_message_id', 'evo:'.$id)->exists()) {
                    continue;
                }
                $message = PersonalInbox::normalize((array) ($record['message'] ?? []), $id, $phone);
                if (! $message) {
                    continue;
                }

                $fromMe = ! empty($key['fromMe']);
                $name = ! $fromMe && ! empty($record['pushName']) ? (string) $record['pushName'] : ($fromMe ? $chatName : null);
                [$contact, $conversation] = self::chatFor($account, $phone, $name);
                $at = self::time($record['messageTimestamp'] ?? null);

                $saved += $this->save($account, $contact, $conversation, $message, $fromMe, $at) ? 1 : 0;
                $latest[$conversation->id] = max($latest[$conversation->id] ?? $at, $at);
            }
        });

        // La lista de chats se ordena por la última actividad: la del historial, no la de hoy.
        foreach ($latest as $conversationId => $at) {
            Conversation::whereKey($conversationId)
                ->where(fn ($q) => $q->whereNull('updated_at')->orWhere('updated_at', '<', $at)->orWhere('created_at', '>=', now()->subMinutes(5)))
                ->update(['updated_at' => $at]);
        }

        return $saved;
    }

    /**
     * Contacto y chat abierto de un número personal. Si no hay chat, se abre uno
     * atendido por el equipo (sin IA ni flujos) y que responde por ese número.
     *
     * @return array{0: Contact, 1: Conversation}
     */
    public static function chatFor(PersonalAccount $account, string $phone, ?string $name): array
    {
        $contact = Contact::firstOrCreate(['whatsapp_id' => $phone], ['nombre_whatsapp' => $name ? mb_substr($name, 0, 100) : null, 'channel' => 'whatsapp']);
        if ($name && empty($contact->nombre_whatsapp)) {
            $contact->update(['nombre_whatsapp' => mb_substr($name, 0, 100)]);
        }

        $conversation = Conversation::where('contact_id', $contact->id)->where('estado', '!=', 'cerrada')->first()
            ?? Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano', 'personal_account_id' => $account->id]);

        return [$contact, $conversation];
    }

    private function save(PersonalAccount $account, Contact $contact, Conversation $conversation, array $message, bool $fromMe, Carbon $at): bool
    {
        $type = $message['type'];
        $node = (array) ($message[$type] ?? []);
        // Los archivos viejos no se descargan: queda el aviso con su texto.
        $body = match ($type) {
            'text' => (string) ($message['text']['body'] ?? ''),
            'location' => (string) ($node['name'] ?? PersonalInbox::label('location')),
            'contacts' => collect($message['contacts'] ?? [])->pluck('name')->filter()->implode(', ') ?: 'Contacto compartido',
            default => trim(PersonalInbox::label($type).' '.($node['caption'] ?? '')),
        };

        $saved = new Message([
            'conversation_id' => $conversation->id,
            'contact_id' => $contact->id,
            'personal_account_id' => $account->id,
            'meta_message_id' => $message['id'],
            'direccion' => $fromMe ? 'outgoing' : 'incoming',
            'origin' => $fromMe ? 'phone' : null,
            'tipo' => $type === 'location' && isset($node['latitude'], $node['longitude']) ? 'location' : 'text',
            'estado' => $fromMe ? 'sent' : 'delivered',
            'texto_cuerpo' => $body,
        ]);
        $saved->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        if ($saved->tipo === 'location') {
            MessageLocation::create([
                'message_id' => $saved->id,
                'latitud' => $node['latitude'],
                'longitud' => $node['longitude'],
                'nombre_lugar' => $node['name'] ?? null,
                'direccion_lugar' => $node['address'] ?? null,
            ]);
        }

        return true;
    }

    private static function time(mixed $timestamp): Carbon
    {
        if (is_array($timestamp)) {
            $timestamp = $timestamp['low'] ?? null; // Baileys a veces manda un Long {low, high}
        }

        return is_numeric($timestamp) && (int) $timestamp > 0
            ? Carbon::createFromTimestamp((int) $timestamp)->setTimezone(config('app.timezone'))
            : now();
    }
}
