<?php

namespace App\Services\Evolution;

use App\Models\PersonalAccount;
use App\Services\Alerts\AlertService;
use Illuminate\Support\Facades\Cache;

/**
 * Avisos de Evolution para un número personal: QR nuevo y cambios de conexión.
 * El QR vive solo en caché (dura segundos y no se guarda en la base).
 */
class EvolutionEvents
{
    public function __construct(protected AlertService $alerts) {}

    public static function qrKey(PersonalAccount $account): string
    {
        return 'evolution-qr:'.$account->id;
    }

    public static function storeQr(PersonalAccount $account, ?array $qr): void
    {
        $qr ? Cache::put(self::qrKey($account), $qr, now()->addSeconds(60)) : Cache::forget(self::qrKey($account));
    }

    public function apply(PersonalAccount $account, string $event, mixed $data): void
    {
        $event = strtolower(str_replace('_', '.', $event)); // «QRCODE_UPDATED» o «qrcode.updated»
        $account->forceFill(['last_webhook_at' => now()])->saveQuietly();

        match ($event) {
            'qrcode.updated' => $this->qr($account, is_array($data) ? $data : []),
            'connection.update' => $this->connection($account, is_array($data) ? $data : []),
            'logout.instance' => $this->closed($account, 'Se cerró la sesión de WhatsApp.'),
            'remove.instance' => $this->closed($account, 'La instancia se borró en el servidor Evolution.'),
            'messages.update' => $this->statuses($account, is_array($data) ? (array_is_list($data) ? $data : [$data]) : []),
            'messages.upsert' => app(PersonalInbox::class)->receive($account, is_array($data) ? (array_is_list($data) ? $data : [$data]) : []),
            // Historial reciente que WhatsApp entrega al vincular el número.
            'messages.set' => app(PersonalHistory::class)->store($account, self::records($data)),
            default => null,
        };
    }

    /** Configura en Evolution el webhook con todos los avisos que necesita la bandeja. */
    public static function syncWebhook(PersonalAccount $account): bool
    {
        try {
            app(EvolutionClient::class)->setWebhook($account, route('webhooks.evolution', $account->webhook_token));
            $account->forceFill(['webhook_synced_at' => now()])->saveQuietly();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** MESSAGES_SET llega como lista o como {messages: [...]}. */
    protected static function records(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }
        $list = array_is_list($data) ? $data : ($data['messages'] ?? [$data]);

        return array_values(array_filter((array) $list, 'is_array'));
    }

    protected function qr(PersonalAccount $account, array $data): void
    {
        if (isset($data['statusCode']) && empty($data['qrcode'])) {
            // Se agotaron los QR sin que nadie escaneara.
            self::storeQr($account, null);
            $account->update(['status' => 'disconnected', 'disconnect_reason' => 'Nadie escaneó el QR a tiempo. Pide uno nuevo.']);

            return;
        }
        self::storeQr($account, EvolutionClient::qrFrom($data['qrcode'] ?? null));
        if (! $account->isConnected()) {
            $account->update(['status' => 'pending_qr']);
        }
    }

    protected function connection(PersonalAccount $account, array $data): void
    {
        $state = $data['state'] ?? null;
        $reason = isset($data['statusReason']) ? (int) $data['statusReason'] : null;

        if ($state === 'open') {
            self::storeQr($account, null);
            $account->update([
                'status' => 'connected',
                'phone' => isset($data['wuid']) ? (string) preg_replace('/@.*$/', '', (string) $data['wuid']) : $account->phone,
                'profile_name' => $data['profileName'] ?? $account->profile_name,
                'profile_picture_url' => isset($data['profilePictureUrl']) ? mb_substr((string) $data['profilePictureUrl'], 0, 1000) : $account->profile_picture_url,
                'last_connected_at' => now(),
                'disconnect_reason' => null,
                'last_error' => null,
            ]);
            // Al conectar se asegura que la instancia avise de todos los mensajes y se trae el historial.
            self::syncWebhook($account);
            \App\Jobs\SyncPersonalChatsJob::dispatch($account->id)->delay(now()->addSeconds(20));
            \App\Jobs\ImportPersonalHistoryJob::dispatch($account->id)->delay(now()->addSeconds(45));

            return;
        }

        if ($state === 'connecting') {
            if (! $account->isConnected()) {
                $account->update(['status' => 'connecting']);
            }

            return;
        }

        if (in_array($state, ['close', 'refused'], true)) {
            // 401: sesión cerrada desde el teléfono. 403: WhatsApp prohibió el número.
            [$status, $text] = match ($reason) {
                401 => ['disconnected', 'Se cerró la sesión desde el teléfono (Dispositivos vinculados).'],
                403 => ['blocked', 'WhatsApp bloqueó o restringió este número.'],
                402, 406 => ['blocked', 'WhatsApp no permite conectar este número ahora.'],
                default => $state === 'refused'
                    ? ['disconnected', 'Nadie escaneó el QR a tiempo. Pide uno nuevo.']
                    : [null, null], // corte pasajero: Evolution reintenta solo
            };
            if ($status) {
                $this->closed($account, $text, $status);
            }
        }
    }

    /** Estados de lo enviado: SERVER_ACK, DELIVERY_ACK, READ, PLAYED o ERROR. Nunca retroceden. */
    protected function statuses(PersonalAccount $account, array $updates): void
    {
        foreach ($updates as $u) {
            if (! is_array($u) || empty($u['keyId']) || (isset($u['fromMe']) && ! $u['fromMe'])) {
                continue;
            }
            $next = match ($u['status'] ?? null) {
                'SERVER_ACK' => 'sent',
                'DELIVERY_ACK' => 'delivered',
                'READ', 'PLAYED' => 'read',
                'ERROR' => 'failed',
                default => null,
            };
            $message = $next ? $account->messages()->where('evolution_message_id', $u['keyId'])->first() : null;
            if (! $message || $message->status === 'failed') {
                continue;
            }
            if ($next === 'failed') {
                if ($message->status === 'sent') {
                    $message->update(['status' => 'failed', 'error' => 'WhatsApp no pudo entregar el mensaje.', 'failed_at' => now()]);
                }

                continue;
            }
            if ((\App\Models\PersonalMessage::RANK[$next] ?? 0) > (\App\Models\PersonalMessage::RANK[$message->status] ?? 0)) {
                $message->update(['status' => $next] + match ($next) {
                    'delivered' => ['delivered_at' => now()],
                    'read' => ['read_at' => now(), 'delivered_at' => $message->delivered_at ?? now()],
                    default => [],
                });
            }
        }
    }

    protected function closed(PersonalAccount $account, string $reason, string $status = 'disconnected'): void
    {
        $wasConnected = $account->isConnected();
        self::storeQr($account, null);
        $account->update(['status' => $status, 'last_disconnected_at' => now(), 'disconnect_reason' => $reason]);

        if ($wasConnected || $status === 'blocked') {
            $this->alerts->send('personal_whatsapp_down', 'Se desconectó un WhatsApp personal', "«{$account->name}»: {$reason}", [
                'url' => route('personal-whatsapp.index', [], false),
                'users' => array_values(array_unique(array_filter([$account->user_id, ...$this->admins()]))),
                'throttle_key' => 'acc-'.$account->id,
                'throttle_minutes' => 10,
            ]);
        }
    }

    /** @return list<int> */
    protected function admins(): array
    {
        return \App\Models\User::where('activo', true)->get()->filter->isSuperAdmin()->pluck('id')->all();
    }
}
