<?php

namespace App\Jobs;

use App\Models\Message;
use App\Models\Conversation;
use App\Models\AiSetting;
use App\Models\PaymentMethod;
use App\Models\DeliveryZone;
use App\Models\IaSection;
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

        // Cargar los últimos 10 mensajes previos de la conversación
        $chatHistory = Message::where('conversation_id', $conversation->id)
            ->where('id', '!=', $this->message->id)
            ->orderBy('created_at', 'desc')
            ->take(10)
            ->get()
            ->reverse()
            ->map(function ($msg) {
                return [
                    'role'    => $msg->direccion === 'outgoing' ? 'assistant' : 'user',
                    'content' => $msg->texto_cuerpo,
                ];
            })
            ->values()
            ->toArray();

        // 3. Cargar secciones con productos y recursos (se usará para la IA y para buscar después)
        $iaSections = IaSection::with([
            'products',
            'resources' => function ($query) {
                $query->wherePivot('is_active', true)->orderByPivot('order');
            }
        ])->where('is_active', true)->get()->map(function ($section) {
            return [
                'name'     => $section->name,
                'products' => $section->products->map(function ($product) {
                    return [
                        'id'    => $product->id,
                        'name'  => $product->nombre,
                        'price' => $product->precio,
                        'unit'  => $product->unidad,
                    ];
                }),
                'resources' => $section->resources->map(function ($resource) {
                    return [
                        'type' => $resource->type,
                        'path' => $resource->type === 'link' ? $resource->path : asset('storage/' . $resource->path),
                        'name' => $resource->name,
                        'order'=> $resource->pivot->order,
                    ];
                }),
            ];
        });

        // 4. Preparar el payload para la IA
        $paymentMethods = PaymentMethod::where('is_active', true)->get();
        $deliveryZones  = DeliveryZone::where('is_active', true)->get();
        $attachment = \App\Models\MessageAttachment::where('message_id', $this->message->id)->first();
        $mediaUrl = null;
        if ($attachment = $this->message->attachments->first()) {
            $mediaUrl = asset('storage/' . $attachment->ruta_archivo);
        }
        $payload = [
            'conversation_id' => $conversation->id,
            'chat_history'    => $chatHistory,
            'contact'         => [
                'name'  => $conversation->contact->nombre_personalizado 
                    ?? $conversation->contact->nombre_whatsapp,
                'phone' => $conversation->contact->whatsapp_id,
            ],
            'message'         => [
                'text'      => $this->message->texto_cuerpo,
                'type'      => $this->message->tipo,
                'media_url' => $mediaUrl,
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
            'ia_sections' => $iaSections, // Enviamos las secciones al prompt
        ];

        try {
            $webhookUrl = config('services.ai.n8n_webhook_url');
            $response = Http::timeout(30)->post($webhookUrl, $payload);

            if ($response->successful()) {
                $aiResult = $response->json();

                // Si n8n devuelve una lista [ { ... } ], aplanamos al primer elemento
                if (isset($aiResult[0]) && is_array($aiResult[0])) {
                    $aiResult = $aiResult[0];
                }

                $whatsappService = app(\App\Services\WhatsAppService::class);

                // 5. Procesar respuesta de texto (siempre presente)
                if (!empty($aiResult['reply_text'])) {
                    $result = $whatsappService->sendText(
                        $conversation->contact->whatsapp_id,
                        $aiResult['reply_text']
                    );

                    $metaMessageId = $result['messages'][0]['id'] ?? null;

                    $newMessage = Message::create([
                        'conversation_id' => $conversation->id,
                        'contact_id'      => $conversation->contact->id,
                        'user_id'         => null,
                        'meta_message_id' => $metaMessageId,
                        'direccion'       => 'outgoing',
                        'tipo'            => 'text',
                        'estado'          => 'sent',
                        'texto_cuerpo'    => $aiResult['reply_text'],
                    ]);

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

                    \App\Events\MessageSent::dispatch($messageData);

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

                // 6. Procesar envío de recurso (usa resource_section + resource_type)
                $sectionName = $aiResult['resource_section'] ?? null;
                $resourceType = $aiResult['resource_type'] ?? null;

                if ($sectionName && $resourceType) {
                    // Buscar la sección asegurando coincidencia sin importar mayúsculas
                    $section = collect($iaSections)->first(function ($s) use ($sectionName) {
                        return mb_strtolower($s['name']) === mb_strtolower($sectionName);
                    });

                    if ($section) {
                        // Buscar el recurso por tipo dentro de los recursos de la sección
                        $resource = collect($section['resources'])->firstWhere('type', $resourceType);

                        if ($resource) {
                            $path = $resource['path'];
                            $tipoMensaje = 'text';
                            $textoCuerpo = '';
                            $resultResource = null;

                            // Enviar según el tipo usando WhatsAppService
                            if ($resourceType === 'image') {
                                $resultResource = $whatsappService->sendImage($conversation->contact->whatsapp_id, $path);
                                $tipoMensaje = 'image';
                                $textoCuerpo = 'Imagen del catálogo';
                            } elseif ($resourceType === 'pdf') {
                                $resultResource = $whatsappService->sendDocument($conversation->contact->whatsapp_id, $path, 'Catalogo.pdf');
                                $tipoMensaje = 'document';
                                $textoCuerpo = 'Documento PDF';
                            } elseif ($resourceType === 'link') {
                                $resultResource = $whatsappService->sendText($conversation->contact->whatsapp_id, $path);
                                $textoCuerpo = $path;
                            } else {
                                Log::warning("Tipo de recurso no soportado: {$resourceType}");
                            }

                            if ($resultResource) {
                                $metaResourceMessageId = $resultResource['messages'][0]['id'] ?? null;

                                $newResourceMessage = Message::create([
                                    'conversation_id' => $conversation->id,
                                    'contact_id'      => $conversation->contact->id,
                                    'user_id'         => null,
                                    'meta_message_id' => $metaResourceMessageId,
                                    'direccion'       => 'outgoing',
                                    'tipo'            => $tipoMensaje,
                                    'estado'          => 'sent',
                                    'texto_cuerpo'    => $textoCuerpo,
                                ]);

                                $attachmentData = null;
                                if ($tipoMensaje !== 'text') {
                                    $attachmentData = [
                                        'url'       => $path,
                                        'mime_type' => $tipoMensaje === 'image' ? 'image/png' : 'application/pdf',
                                        'file_name' => basename($path),
                                    ];
                                }

                                $resourceMessageData = [
                                    'id'              => $newResourceMessage->id,
                                    'conversation_id' => $newResourceMessage->conversation_id,
                                    'texto_cuerpo'    => $newResourceMessage->texto_cuerpo,
                                    'tipo'            => $newResourceMessage->tipo,
                                    'direccion'       => $newResourceMessage->direccion,
                                    'created_at'      => $newResourceMessage->created_at,
                                    'attachment'      => $attachmentData,
                                    'location'        => null,
                                    'reply_to'        => null,
                                    'urls'            => [],
                                ];

                                \App\Events\MessageSent::dispatch($resourceMessageData);
                            }
                        } else {
                            Log::warning("No se encontró recurso de tipo '{$resourceType}' en la sección '{$sectionName}'");
                        }
                    } else {
                        Log::warning("Sección no encontrada en Laravel: '{$sectionName}'");
                    }
                }

                // 7. Alertas de la IA
                if (!empty($aiResult['create_alert'])) {
                    $conversation->update(['estado' => 'humano']);
                    \App\Models\AiAlert::create([
                        'conversation_id' => $conversation->id,
                        'order_id'        => $aiResult['order_id'] ?? null,
                        'type'            => $aiResult['alert_type'] ?? 'pago_revision',
                        'severity'        => $aiResult['alert_severity'] ?? 'alta',
                        'key_message'     => $this->message->texto_cuerpo ?? '[Imagen o archivo adjunto]',
                        'ai_context'      => $aiResult['alert_reason'] ?? 'La IA identificó un evento que requiere verificación humana.',
                    ]);
                // 3. Notificar al panel vía Evento de conversación actualizada
                    \App\Events\ConversationUpdated::dispatch([
                        'id'            => $conversation->id,
                        'contact_name'  => $conversation->contact->nombre_whatsapp ?? $conversation->contact->whatsapp_id,
                        'whatsapp_id'   => $conversation->contact->whatsapp_id,
                        'estado'        => 'humano', // Estado actualizado a humano
                        'last_message'  => 'IA: ' . $aiResult['reply_text'],
                        'last_time'     => now()->diffForHumans(),
                        'unread_count'  => $conversation->contact->contador_sin_leer,
                    ]);
                }
            }
        } catch (\Exception $e) {
            Log::error("Error procesando IA para la conversación {$conversation->id}: " . $e->getMessage());
        }
    }
}