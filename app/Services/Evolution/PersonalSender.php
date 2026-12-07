<?php

namespace App\Services\Evolution;

use App\Jobs\ProcessPersonalQueueJob;
use App\Models\PersonalAccount;
use App\Models\PersonalChat;
use App\Models\PersonalMessage;
use App\Models\User;
use InvalidArgumentException;

/**
 * Punto único para mandar algo por un número personal: se guarda «en cola» y
 * ProcessPersonalQueueJob lo envía de a uno, con pausas al azar y «escribiendo…».
 */
class PersonalSender
{
    public const MEDIA_TYPES = ['image', 'video', 'audio', 'document'];

    /**
     * @param  array{type?: string, text?: ?string, media_path?: ?string, mime_type?: ?string, filename?: ?string, source_message_id?: ?int}  $data
     */
    public function queue(PersonalAccount $account, PersonalChat|string $to, array $data, ?User $user = null): PersonalMessage
    {
        $chat = $to instanceof PersonalChat ? $to : null;
        $jid = $chat ? $chat->remote_jid : self::normalizeNumber($to);
        if ($chat && $chat->personal_account_id !== $account->id) {
            throw new InvalidArgumentException('Ese chat es de otro número.');
        }

        $type = $data['type'] ?? 'text';
        $type = $type === 'sticker' ? 'image' : $type;
        if ($type !== 'text' && ! in_array($type, self::MEDIA_TYPES, true)) {
            throw new InvalidArgumentException('Ese tipo de mensaje no se puede enviar por WhatsApp personal.');
        }
        if ($type === 'text' && trim((string) ($data['text'] ?? '')) === '') {
            throw new InvalidArgumentException('El mensaje está vacío.');
        }
        if ($type !== 'text' && empty($data['media_path'])) {
            throw new InvalidArgumentException('Falta el archivo.');
        }

        $message = PersonalMessage::create([
            'personal_account_id' => $account->id,
            'personal_chat_id' => $chat?->id ?? PersonalChat::where('personal_account_id', $account->id)->whereIn('remote_jid', [$jid, $jid.'@s.whatsapp.net'])->value('id'),
            'remote_jid' => $jid,
            'type' => $type,
            'body' => $data['text'] ?? null,
            // Se usa la ruta del archivo que ya existe: no se copia (sin duplicados en disco).
            'media_path' => $data['media_path'] ?? null,
            'mime_type' => $data['mime_type'] ?? null,
            'filename' => $data['filename'] ?? null,
            'source_message_id' => $data['source_message_id'] ?? null,
            // Mensaje de la bandeja de chats al que corresponde (su estado se copia allí).
            'message_id' => $data['message_id'] ?? null,
            'user_id' => $user?->id,
            'status' => 'queued',
        ]);

        ProcessPersonalQueueJob::dispatch($account->id)->afterCommit();

        return $message;
    }

    /** «+51 987-654-321» → «51987654321»; un jid se deja igual. */
    public static function normalizeNumber(string $value): string
    {
        $value = trim($value);
        if (str_contains($value, '@')) {
            return $value;
        }
        $digits = preg_replace('/\D+/', '', $value);
        if (strlen($digits) < 8 || strlen($digits) > 15) {
            throw new InvalidArgumentException('Escribe el número con código de país, por ejemplo 51987654321.');
        }

        return $digits;
    }

    /** Milisegundos de «escribiendo…»: proporcional al texto, con algo de azar. */
    public static function typingMs(PersonalMessage $message): int
    {
        if ($message->type !== 'text') {
            return random_int(1500, 3500);
        }

        return min(7000, max(1200, mb_strlen((string) $message->body) * 45)) + random_int(0, 800);
    }
}
