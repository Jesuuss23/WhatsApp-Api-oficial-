<?php

namespace App\Services\Audit;

use App\Models\Audit;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sala de voz de las auditorías con LiveKit (Cloud o servidor propio).
 *
 * El CRM nunca transmite audio: solo firma un pase (JWT) para que el navegador
 * entre a la sala de esa auditoría. Pasar de LiveKit Cloud a un servidor
 * propio es cambiar LIVEKIT_URL, LIVEKIT_API_KEY y LIVEKIT_API_SECRET.
 */
class LiveKit
{
    /** Duración del pase. LiveKit lo renueva solo mientras la persona siga conectada. */
    public const TTL = 6 * 3600;

    public function configured(): bool
    {
        return filled($this->url()) && filled(config('services.livekit.api_key')) && filled(config('services.livekit.api_secret'));
    }

    public function url(): ?string
    {
        $url = trim((string) config('services.livekit.url'));

        return $url === '' ? null : rtrim($url, '/');
    }

    /** Nombre de la sala: fijo por auditoría y distinto entre instalaciones que compartan el mismo proyecto de LiveKit. */
    public function roomName(Audit $audit): string
    {
        return 'crm-audit-'.$audit->id.'-'.substr(hash_hmac('sha256', 'audit-'.$audit->id, (string) config('app.key')), 0, 10);
    }

    public static function identity(User $user): string
    {
        return 'user-'.$user->id;
    }

    /** Pase para entrar a la sala. Quien dirige (permiso de auditoría) puede además silenciar o sacar participantes. */
    public function token(User $user, Audit $audit, bool $host): string
    {
        $now = time();

        return $this->sign([
            'iss' => config('services.livekit.api_key'),
            'sub' => self::identity($user),
            'name' => (string) $user->nombre,
            'nbf' => $now - 10,
            'exp' => $now + self::TTL,
            'jti' => self::identity($user).'-'.$now,
            'metadata' => json_encode(['user_id' => $user->id, 'host' => $host]),
            'video' => [
                'room' => $this->roomName($audit),
                'roomJoin' => true,
                'canPublish' => true,
                'canSubscribe' => true,
                'canPublishData' => true,
                'canPublishSources' => ['microphone', 'screen_share', 'screen_share_audio'],
                'roomAdmin' => $host,
            ],
        ]);
    }

    /** Cierra la sala para todos (al cerrar la auditoría). Si falla, la sala se apaga sola cuando queda vacía. */
    public function deleteRoom(Audit $audit): bool
    {
        if (! $this->configured()) {
            return false;
        }
        $now = time();
        $token = $this->sign([
            'iss' => config('services.livekit.api_key'),
            'nbf' => $now - 10,
            'exp' => $now + 60,
            'video' => ['roomCreate' => true, 'room' => $this->roomName($audit)],
        ]);

        try {
            $response = Http::withToken($token)->timeout(5)->acceptJson()
                ->post($this->httpUrl().'/twirp/livekit.RoomService/DeleteRoom', ['room' => $this->roomName($audit)]);

            // 404: la sala ya no existía (nadie había entrado o ya se vació).
            return $response->successful() || $response->status() === 404;
        } catch (\Throwable $e) {
            Log::warning('LiveKit: no se pudo cerrar la sala', ['audit' => $audit->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** La API de servidor usa https aunque el navegador se conecte por wss. */
    public function httpUrl(): string
    {
        return preg_replace(['#^wss://#i', '#^ws://#i'], ['https://', 'http://'], (string) $this->url());
    }

    private function sign(array $claims): string
    {
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $head = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $b64(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $head.'.'.$body.'.'.$b64(hash_hmac('sha256', $head.'.'.$body, (string) config('services.livekit.api_secret'), true));
    }
}
