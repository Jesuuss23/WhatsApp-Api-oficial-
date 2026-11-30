<?php

namespace App\Jobs;

use App\Models\AlertSetting;
use App\Models\PushSubscription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Notificación push del navegador (funciona con la pestaña cerrada o en el celular).
 */
class SendWebPushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public array $userIds, public array $payload) {}

    public function handle(): void
    {
        $subscriptions = PushSubscription::whereIn('user_id', $this->userIds)->get();
        if ($subscriptions->isEmpty()) {
            return;
        }

        $settings = AlertSetting::current();
        if (! $settings->vapid_public_key || ! $settings->vapid_private_key) {
            return;
        }

        $webPush = new WebPush([
            'VAPID' => [
                'subject' => config('app.url') ?: 'mailto:admin@localhost',
                'publicKey' => $settings->vapid_public_key,
                'privateKey' => $settings->vapid_private_key,
            ],
        ], ['TTL' => 3600, 'urgency' => $this->payload['severity'] === 'critica' ? 'high' : 'normal']);

        $message = json_encode([
            'title' => $this->payload['title'],
            'body' => $this->payload['body'],
            'url' => $this->payload['url'] ?? '/dashboard',
            'tag' => $this->payload['alert_type'],
            'severity' => $this->payload['severity'],
        ], JSON_UNESCAPED_UNICODE);

        foreach ($subscriptions as $sub) {
            $webPush->queueNotification(Subscription::create([
                'endpoint' => $sub->endpoint,
                'publicKey' => $sub->public_key,
                'authToken' => $sub->auth_token,
                'contentEncoding' => 'aes128gcm',
            ]), $message);
        }

        foreach ($webPush->flush() as $report) {
            $endpoint = $report->getRequest()->getUri()->__toString();

            if ($report->isSuccess()) {
                PushSubscription::where('endpoint', $endpoint)->update(['last_used_at' => now()]);
            } elseif ($report->isSubscriptionExpired()) {
                // El navegador anuló la suscripción: se borra.
                PushSubscription::where('endpoint', $endpoint)->delete();
            }
        }
    }
}
