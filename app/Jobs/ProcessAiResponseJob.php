<?php

namespace App\Jobs;

use App\Models\Message;
use App\Models\Conversation;
use App\Models\AiSetting;
use App\Models\PaymentMethod;
use App\Models\DeliveryZone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ProcessAiResponseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $message;

    public function __construct(Message $message)
    {
        $this->message = $message;
    }

    public function handle(): void
    {
        $conversation = $this->message->conversation;
        $aiSettings = AiSetting::first();

        // 1. Validaciones previas
        if (!$aiSettings || !$aiSettings->is_global_active || $conversation->estado !== 'bot') {
            return;
        }

        // 2. Verificar palabras clave de derivación
        $keywords = $aiSettings->handoff_keywords ?? ['asesor', 'reclamo', 'denuncia', 'humano', 'gerente'];
        foreach ($keywords as $word) {
            if (mb_strpos(mb_strtolower($this->message->texto_cuerpo), mb_strtolower($word)) !== false) {
                $conversation->update(['estado' => 'humano']);

                \App\Models\AiAlert::create([
                    'conversation_id' => $conversation->id,
                    'type'            => 'derivacion_humana',
                    'severity'        => 'media',
                    'key_message'     => $this->message->texto_cuerpo,
                    'ai_context'      => 'El cliente solicitó atención humana explícitamente o usó una palabra clave de reclamo.',
                ]);
                return;
            }
        }

        // 3. Preparar el payload para la IA
        $paymentMethods = PaymentMethod::where('is_active', true)->get();
        $deliveryZones  = DeliveryZone::where('is_active', true)->get();

        $payload = [
            'conversation_id' => $conversation->id,
            'contact'         => [
                'name'  => $conversation->contact->nombre_personalizado 
            ?? $conversation->contact->nombre_whatsapp,
                'phone' => $conversation->contact->whatsapp_id,
            ],
            'message'         => [
                'text'       => $this->message->texto_cuerpo,
                'type'       => $this->message->tipo,
                'media_url'  => $this->message->media_url ?? null,
            ],
            'meta_ads_context' => $this->message->referral_data ?? null,
            'system_config'    => [
                'bot_name'      => $aiSettings->bot_name,
                'bot_role'      => $aiSettings->bot_role,
                'tone'          => $aiSettings->tone,
                'system_prompt' => $aiSettings->system_prompt,
            ],
            'business_data'    => [
                'payment_methods' => $paymentMethods,
                'delivery_zones'  => $deliveryZones,
            ],
        ];

        try {
            $webhookUrl = config('services.ai.n8n_webhook_url');
            $response = Http::timeout(30)->post($webhookUrl, $payload);

            if ($response->successful()) {
                $aiResult = $response->json();

                // 4. Procesar respuesta de texto
                if (!empty($aiResult['reply_text'])) {
                    $whatsappService = app(\App\Services\WhatsAppService::class);
                    $result = $whatsappService->sendText(
                        $conversation->contact->whatsapp_id,
                        $aiResult['reply_text']
                    );

                    $metaMessageId = $result['messages'][0]['id'] ?? null;

                    $newMessage = \App\Models\Message::create([
                        'conversation_id' => $conversation->id,
                        'contact_id'      => $conversation->contact->id,
                        'user_id'         => null, // IA
                        'meta_message_id' => $metaMessageId,
                        'direccion'       => 'outgoing',
                        'tipo'            => 'text',
                        'estado'          => 'sent',
                        'texto_cuerpo'    => $aiResult['reply_text'],
                    ]);

                    // Construir manualmente el array para el evento, igual que en ChatController@send
                    $messageData = [
                        'id'               => $newMessage->id,
                        'conversation_id'  => $newMessage->conversation_id,
                        'texto_cuerpo'     => $newMessage->texto_cuerpo,
                        'tipo'             => $newMessage->tipo,
                        'direccion'        => $newMessage->direccion,
                        'created_at'       => $newMessage->created_at,
                        'attachment'       => null,
                        'location'         => null,
                        'reply_to'         => null,
                        'urls'             => [],
                    ];

                    // Emitir evento en tiempo real
                    \App\Events\MessageSent::dispatch($messageData);

                    // Actualizar lista de conversaciones
                    $contact = $conversation->contact;
                    \App\Events\ConversationUpdated::dispatch([
                        'id'                         => $conversation->id,
                        'contact_name'               => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
                        'whatsapp_id'                => $contact->whatsapp_id,
                        'estado'                     => $conversation->estado,
                        'asignado_a'                 => $conversation->user ? $conversation->user->nombre : null,
                        'ultimo_agente'              => 'IA',
                        'ultimo_mensaje_agente_hace' => 'ahora',
                        'last_message'               => 'IA: ' . $aiResult['reply_text'],
                        'last_time'                  => now()->diffForHumans(),
                        'unread_count'               => $contact->contador_sin_leer,
                        'ultimo_lector_id'           => null,
                        'tags'                       => $contact->tags->map(fn($t) => [
                            'id'        => $t->id,
                            'nombre'    => $t->nombre,
                            'color_hex' => $t->color_hex,
                        ]),
                    ]);
                }

                // 5. Alertas de la IA
                if (!empty($aiResult['create_alert'])) {
                    \App\Models\AiAlert::create([
                        'conversation_id' => $conversation->id,
                        'order_id'        => $aiResult['order_id'] ?? null,
                        'type'            => $aiResult['alert_type'] ?? 'pago_revision',
                        'severity'        => $aiResult['alert_severity'] ?? 'alta',
                        'key_message'     => $this->message->texto_cuerpo,
                        'ai_context'      => $aiResult['alert_reason'] ?? 'La IA identificó un evento que requiere verificación humana.',
                    ]);
                }
            }
        } catch (\Exception $e) {
            Log::error("Error procesando IA para la conversación {$conversation->id}: " . $e->getMessage());
        }
    }
}