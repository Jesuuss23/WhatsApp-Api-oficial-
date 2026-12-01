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
            default => null,
        };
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
