<?php

namespace App\Jobs;

use App\Models\Message;
use App\Models\Conversation;
use App\Models\AiSetting;
use App\Models\PaymentMethod;
use App\Models\DeliveryZone;
use App\Models\IaSection;
use App\Models\Tag;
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
        // ==========================================
        // 💡 2.5. CONTROL DE LÍMITE DE INTERCAMBIOS (MÁXIMO 3)
        // ==========================================
        $aiMessageCount = Message::where('conversation_id', $conversation->id)
            ->where('direccion', 'outgoing')
            ->count();

        if ($aiMessageCount >= 3) {
            $conversation->update(['estado' => 'humano']);

            $tag = Tag::firstOrCreate(
                ['nombre' => 'Lead Frío'], 
                ['color_hex' => '#E74C3C']
            );

            $conversation->contact->tags()->syncWithoutDetaching([$tag->id]);

            \App\Models\AiAlert::create([
                'conversation_id' => $conversation->id,
                'type'            => 'limite_intercambios',
                'severity'        => 'baja',
                'key_message'     => $this->message->texto_cuerpo,
                'ai_context'      => 'La IA alcanzó el límite de 3 intercambios sin concretar venta. Se etiquetó como Lead Frío y se derivó a humano.',
                'is_resolved'     => false,
            ]);

            return; 
        }
        // 3. Cargar secciones con productos y recursos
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
        $paymentMethods = PaymentMethod::where('is_active', true)->get()->map(function ($pm) {
            return [
                'id'             => $pm->id,
                'type'           => $pm->type,
                'title'          => $pm->title,
                'account_number' => $pm->account_number,
                'account_holder' => $pm->account_holder,
                'qr_image'       => $pm->qr_image ? asset('storage/' . $pm->qr_image) : null,
                'is_active'      => $pm->is_active,
            ];
        });
        
        $deliveryZones = DeliveryZone::where('is_active', true)->get();
        
        $attachment = \App\Models\MessageAttachment::where('message_id', $this->message->id)->first();
        $mediaUrl = null;
        if ($attachment) {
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
            'ia_sections' => $iaSections,
        ];

        try {
            $webhookUrl = config('services.ai.n8n_webhook_url');
            $response = Http::timeout(30)->post($webhookUrl, $payload);

            if ($response->successful()) {
                $aiResult = $response->json();

                if (isset($aiResult[0]) && is_array($aiResult[0])) {
                    $aiResult = $aiResult[0];
                }

                $whatsappService = app(\App\Services\WhatsAppService::class);

                // 5. Procesar respuesta de texto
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

                $sectionName = $aiResult['resource_section'] ?? null;
                $resourceType = $aiResult['resource_type'] ?? null;

                if ($sectionName && $resourceType) {
                    $path = null;
                    $rawStoragePath = null; 

                    // A) Buscar en catálogo por sección
                    $section = collect($iaSections)->first(function ($s) use ($sectionName) {
                        return mb_strtolower($s['name']) === mb_strtolower($sectionName);
                    });

                    if ($section) {
                        $resource = collect($section['resources'])->firstWhere('type', $resourceType);
                        $path = $resource['path'] ?? null;
                    } 
                    // B) Si no es catálogo, buscar si es un QR de Pago
                    elseif (in_array(mb_strtolower($sectionName), ['pago', 'metodopago', 'yape', 'plin', 'qr'])) {
                        $pmWithQr = PaymentMethod::where('is_active', true)->whereNotNull('qr_image')->first();
                        if ($pmWithQr) {
                            $rawStoragePath = $pmWithQr->qr_image; // ej: "payment_methods/qr.png"
                            $path = asset('storage/' . $pmWithQr->qr_image);
                        }
                    }

                    // C) Si se encontró un Path válido, se realiza el envío
                    if ($path) {
                        $tipoMensaje = 'text';
                        $textoCuerpo = '';
                        $resultResource = null;

                        if ($resourceType === 'image') {
                            $resultResource = $whatsappService->sendImage($conversation->contact->whatsapp_id, $path);
                            $tipoMensaje = 'image';
                            $textoCuerpo = 'Imagen / QR';
                        } elseif ($resourceType === 'pdf') {
                            $resultResource = $whatsappService->sendDocument($conversation->contact->whatsapp_id, $path, 'Catalogo.pdf');
                            $tipoMensaje = 'document';
                            $textoCuerpo = 'Documento PDF';
                        } elseif ($resourceType === 'link') {
                            $resultResource = $whatsappService->sendText($conversation->contact->whatsapp_id, $path);
                            $textoCuerpo = $path;
                        }

                        if ($resultResource) {
                            $metaResourceMessageId = $resultResource['messages'][0]['id'] ?? null;

                            // 1. Crear el Mensaje Outgoing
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

                            // 2. 💡 GUARDAR EL REGISTRO EN LA TABLA message_attachments (CRUCIAL)
                            if ($tipoMensaje !== 'text' && $rawStoragePath) {
                                \App\Models\MessageAttachment::create([
                                    'message_id'      => $newResourceMessage->id,
                                    'ruta_archivo'    => $rawStoragePath,
                                    'mime_type'       => $tipoMensaje === 'image' ? 'image/png' : 'application/pdf',
                                    'tamano_bytes'    => \Illuminate\Support\Facades\Storage::disk('public')->exists($rawStoragePath) 
                                                            ? \Illuminate\Support\Facades\Storage::disk('public')->size($rawStoragePath) 
                                                            : 0,
                                    'nombre_original' => basename($rawStoragePath),
                                ]);
                            }

                            // 3. Estructurar el adjunto para WebSockets en tiempo real
                            $attachmentData = null;
                            if ($tipoMensaje !== 'text') {
                                $attachmentData = [
                                    'url'       => $path,
                                    'mime_type' => $tipoMensaje === 'image' ? 'image/png' : 'application/pdf',
                                    'filename'  => basename($path),
                                    'ruta'      => $rawStoragePath,
                                ];
                            }

                            $resourceMessageData = [
                                'id'               => $newResourceMessage->id,
                                'conversation_id'  => $newResourceMessage->conversation_id,
                                'texto_cuerpo'     => $newResourceMessage->texto_cuerpo,
                                'tipo'             => $newResourceMessage->tipo,
                                'direccion'        => $newResourceMessage->direccion,
                                'created_at'       => $newResourceMessage->created_at,
                                'attachment'       => $attachmentData, // 👈 Lleva la URL directa para la vista en tiempo real
                                'location'         => null,
                                'reply_to'         => null,
                                'urls'             => [],
                            ];

                            \App\Events\MessageSent::dispatch($resourceMessageData);
                        }
                    } else {
                        Log::warning("No se encontró recurso/path válido para sección '{$sectionName}' y tipo '{$resourceType}'");
                    }
                }

                // 6.5 PROCESAR CREACIÓN DE PEDIDO AUTOMÁTICO DE IA
                if (!empty($aiResult['order_data']) && is_array($aiResult['order_data'])) {
                    $orderData = $aiResult['order_data'];

                    if (!empty($orderData['client_name']) && !empty($orderData['phone']) && !empty($orderData['address']) && !empty($orderData['district']) && !empty($orderData['order_details'])) {
                        
                        $order = \App\Models\Order::create([
                            'conversation_id'   => $conversation->id,
                            'contact_id'        => $conversation->contact->id,
                            'seller_type'       => 'ia',
                            'user_id'           => null,
                            'client_name'       => $orderData['client_name'],
                            'phone'             => $orderData['phone'],
                            'address'           => $orderData['address'],
                            'district'          => $orderData['district'],
                            'reference'         => $orderData['reference'] ?? null,
                            'order_details'     => $orderData['order_details'],
                            'subtotal'          => $orderData['subtotal'] ?? 0,
                            'delivery_cost'     => $orderData['delivery_cost'] ?? 0,
                            'total'             => $orderData['total'] ?? 0,
                            'payment_method_id' => $orderData['payment_method_id'] ?? null,
                            'context'           => $orderData['context'] ?? 'Pedido generado por IA',
                            'status'            => 'pago_revision',
                        ]);

                        if ($this->message->attachments->first()) {
                            $attachment = $this->message->attachments->first();
                            $order->update(['payment_proof_photo' => $attachment->ruta_archivo]);
                        }

                        \App\Models\AiAlert::create([
                            'conversation_id' => $conversation->id,
                            'order_id'        => $order->id,
                            'type'            => 'pago_revision',
                            'severity'        => 'alta',
                            'key_message'     => $this->message->texto_cuerpo ?? 'Pedido generado por IA',
                            'ai_context'      => $orderData['context'] ?? 'La IA ha generado un nuevo pedido que requiere revisión.',
                            'is_resolved'     => false,
                        ]);

                        $mensajeConfirmacion = "✅ Tu pedido ha sido registrado. Te enviaremos los detalles en breve. Si tienes alguna duda, no dudes en consultarnos.";
                        $resultConfirm = $whatsappService->sendText($conversation->contact->whatsapp_id, $mensajeConfirmacion);
                        $metaConfirmId = $resultConfirm['messages'][0]['id'] ?? null;

                        $confirmMessage = Message::create([
                            'conversation_id' => $conversation->id,
                            'contact_id'      => $conversation->contact->id,
                            'user_id'         => null,
                            'meta_message_id' => $metaConfirmId,
                            'direccion'       => 'outgoing',
                            'tipo'            => 'text',
                            'estado'          => 'sent',
                            'texto_cuerpo'    => $mensajeConfirmacion,
                        ]);

                        \App\Events\MessageSent::dispatch([
                            'id'              => $confirmMessage->id,
                            'conversation_id' => $confirmMessage->conversation_id,
                            'texto_cuerpo'    => $confirmMessage->texto_cuerpo,
                            'tipo'            => $confirmMessage->tipo,
                            'direccion'       => $confirmMessage->direccion,
                            'created_at'      => $confirmMessage->created_at,
                            'attachment'      => null,
                            'location'        => null,
                            'reply_to'        => null,
                            'urls'            => [],
                        ]);

                        \App\Events\ConversationUpdated::dispatch([
                            'id'            => $conversation->id,
                            'contact_name'  => $conversation->contact->nombre_whatsapp ?? $conversation->contact->whatsapp_id,
                            'whatsapp_id'   => $conversation->contact->whatsapp_id,
                            'estado'        => $conversation->estado,
                            'last_message'  => 'IA: Pedido generado automáticamente',
                            'last_time'     => now()->diffForHumans(),
                            'unread_count'  => $conversation->contact->contador_sin_leer,
                        ]);
                    }
                }

                // 7. Alertas de la IA (solo si NO se generó un pedido completo)
                if (!empty($aiResult['create_alert']) && empty($aiResult['order_data'])) {
                    $conversation->update(['estado' => 'humano']);
                    \App\Models\AiAlert::create([
                        'conversation_id' => $conversation->id,
                        'order_id'        => null,
                        'type'            => $aiResult['alert_type'] ?? 'derivacion_humana',
                        'severity'        => $aiResult['alert_severity'] ?? 'alta',
                        'key_message'     => $this->message->texto_cuerpo ?? '[Imagen o archivo adjunto]',
                        'ai_context'      => $aiResult['alert_reason'] ?? 'La IA requiere intervención humana.',
                        'is_resolved'     => false,
                    ]);

                    \App\Events\ConversationUpdated::dispatch([
                        'id'            => $conversation->id,
                        'contact_name'  => $conversation->contact->nombre_whatsapp ?? $conversation->contact->whatsapp_id,
                        'whatsapp_id'   => $conversation->contact->whatsapp_id,
                        'estado'        => 'humano',
                        'last_message'  => 'IA: Derivación a asesor',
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