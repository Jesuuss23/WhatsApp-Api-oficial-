<?php

namespace App\Services\Alerts;

use App\Models\AlertSetting;
use App\Models\CulqiSetting;
use App\Services\Payments\CulqiClient;
use App\Services\Payments\CulqiException;
use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\WhatsApp\WhatsAppConfig;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Revisa cada pocos minutos que las piezas críticas sigan funcionando y
 * avisa al equipo si algo se cae. Cada chequeo devuelve ok | warn | fail.
 */
class HealthMonitor
{
    public const QUEUE_STUCK_MINUTES = 5;

    public function __construct(protected AlertService $alerts) {}

    /**
     * @return array<string, array{status: string, message: string}>
     */
    public function run(): array
    {
        $settings = AlertSetting::current();

        $results = [
            'whatsapp' => $this->checkWhatsApp(),
            'webhook' => $this->checkWebhook($settings),
            'queue' => $this->checkQueue(),
            'culqi' => $this->checkCulqi(),
        ];

        $settings->update(['health' => $results, 'last_health_at' => now()]);

        return $results;
    }

    public function checkWhatsApp(): array
    {
        $config = WhatsAppConfig::resolve();
        if (! $config->isConfigured()) {
            return self::result('warn', 'WhatsApp no está configurado.');
        }

        try {
            (new WhatsAppService($config))->phoneNumberInfo();
        } catch (WhatsAppApiException $e) {
            if (in_array($e->metaCode, ['190', '10', '200'], true)) {
                $config->account?->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);
                $this->alerts->send('whatsapp_token_invalid', 'WhatsApp rechazó el token de acceso', $e->getMessage(), [
                    'url' => route('settings.whatsapp.edit', [], false),
                    'throttle_key' => 'token',
                    'throttle_minutes' => 30,
                ]);

                return self::result('fail', $e->getMessage());
            }

            // Fallas de red o de Meta: no es culpa del token, se reporta sin alerta.
            return self::result('warn', 'No se pudo consultar a Meta: '.$e->getMessage());
        }

        return self::result('ok', 'Token válido.');
    }

    public function checkWebhook(AlertSetting $settings): array
    {
        $account = WhatsAppConfig::resolve()->account;
        if (! $account) {
            return self::result('warn', 'Sin cuenta de WhatsApp.');
        }

        $hours = max(1, (int) ($settings->webhook_silence_hours ?: 12));
        $last = $account->last_webhook_at;

        if (! $last) {
            return self::result('warn', 'Todavía no llegó ningún evento de WhatsApp.');
        }

        if ($last->lt(now()->subHours($hours))) {
            $message = "No llegan eventos de WhatsApp desde {$last->diffForHumans()}. Revisa el webhook en Meta.";
            $this->alerts->send('webhook_silent', 'WhatsApp no envía eventos', $message, [
                'url' => route('settings.whatsapp.edit', [], false),
                'throttle_key' => 'silent',
                'throttle_minutes' => 60 * 6,
            ]);

            return self::result('fail', $message);
        }

        return self::result('ok', 'Último evento '.$last->diffForHumans().'.');
    }

    public function checkQueue(): array
    {
        // Funciona con cualquier driver (database o Redis): system:heartbeat
        // envía una prueba de vida cada minuto y el worker la marca al procesarla.
        $sent = (int) Cache::get('heartbeat:queue_sent', 0);
        $done = (int) Cache::get('heartbeat:queue', 0);
        $failed = Schema::hasTable('failed_jobs')
            ? DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count()
            : 0;

        if ($sent && $done < $sent && $sent < now()->subMinutes(self::QUEUE_STUCK_MINUTES)->getTimestamp()) {
            $pending = self::queueSize();
            $message = 'La cola no procesa trabajos hace más de '.self::QUEUE_STUCK_MINUTES.' minutos'
                .($pending !== null ? " ({$pending} esperando)" : '').'. Revisa que el worker (queue:work) esté corriendo.';
            $this->alerts->send('queue_stuck', 'La cola de trabajos está detenida', $message, [
                'url' => route('system.index', [], false),
                'throttle_key' => 'stuck',
                'throttle_minutes' => 30,
            ]);

            return self::result('fail', $message);
        }

        if (! $sent) {
            return self::result('warn', 'Todavía no hay pruebas de vida de la cola (¿corre el scheduler?).');
        }

        return $failed > 0
            ? self::result('warn', "{$failed} trabajos fallidos en las últimas 24 h.")
            : self::result('ok', 'La cola avanza con normalidad.');
    }

    public static function queueSize(): ?int
    {
        try {
            return \Illuminate\Support\Facades\Queue::size();
        } catch (\Throwable) {
            return null;
        }
    }

    public function checkCulqi(): array
    {
        $settings = CulqiSetting::current();
        if (! $settings->isReady()) {
            return self::result('ok', 'Pagos en línea desactivados.');
        }

        // Basta con consultar Culqi una vez por hora.
        $cached = Cache::get('health:culqi');
        if ($cached) {
            return $cached;
        }

        try {
            CulqiClient::make()->ping();
            $result = self::result('ok', 'Llaves válidas ('.($settings->mode === 'live' ? 'producción' : 'prueba').').');
        } catch (CulqiException $e) {
            if (in_array($e->httpStatus, [401, 403], true)) {
                $settings->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);
                $this->alerts->send('culqi_keys_invalid', 'Culqi rechazó las llaves', $e->getMessage(), [
                    'url' => route('settings.culqi.edit', [], false),
                    'throttle_key' => 'keys',
                    'throttle_minutes' => 60,
                ]);
                $result = self::result('fail', $e->getMessage());
            } else {
                $result = self::result('warn', 'No se pudo consultar a Culqi: '.$e->getMessage());
            }
        }

        Cache::put('health:culqi', $result, now()->addHour());

        return $result;
    }

    private static function result(string $status, string $message): array
    {
        return ['status' => $status, 'message' => $message, 'checked_at' => now()->toIso8601String()];
    }
}
