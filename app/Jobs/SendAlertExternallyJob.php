<?php

namespace App\Jobs;

use App\Models\AlertSetting;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Copia de una alerta por WhatsApp a un número interno o por correo.
 */
class SendAlertExternallyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public string $channel, public array $payload) {}

    public function handle(): void
    {
        $settings = AlertSetting::current();
        $text = "🔔 {$this->payload['title']}\n{$this->payload['body']}";
        if (! empty($this->payload['url'])) {
            $text .= "\n".url($this->payload['url']);
        }

        if ($this->channel === 'whatsapp' && $settings->whatsapp_number) {
            try {
                // Solo llega si ese número escribió al negocio en las últimas 24 h.
                app(WhatsAppService::class)->sendText($settings->whatsapp_number, $text);
            } catch (\Throwable $e) {
                Log::warning('No se pudo enviar la alerta por WhatsApp: '.$e->getMessage());
            }
        }

        if ($this->channel === 'email' && $settings->email) {
            Mail::raw($text, function ($mail) use ($settings) {
                $mail->to($settings->email)->subject('['.strtoupper($this->payload['severity']).'] '.$this->payload['title']);
            });
        }
    }
}
