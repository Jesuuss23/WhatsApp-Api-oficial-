<?php

namespace App\Console\Commands;

use App\Models\Automation;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\WhatsAppService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class ProcessAutomations extends Command
{
    protected $signature = 'automations:process';
    protected $description = 'Procesa automatizaciones de mensajes basadas en tags';

    public function handle()
    {
        $automations = Automation::where('is_active', true)
            ->where(function ($query) {
                $query->whereNull('last_run_at')
                      ->orWhereRaw('TIMESTAMPDIFF(MINUTE, last_run_at, NOW()) >= frequency_minutes');
            })
            ->get();

        $whatsapp = app(WhatsAppService::class);

        foreach ($automations as $automation) {
            $tagIds = $automation->tag_ids;
            if (empty($tagIds)) continue;

            // 💡 1. Actualizamos last_run_at de inmediato para bloquear ejecuciones simultáneas del Cron
            $automation->update(['last_run_at' => now()]);

            $conversations = Conversation::where('estado', '!=', 'cerrada')
                ->whereHas('contact.tags', fn($q) => $q->whereIn('tags.id', $tagIds))
                ->with('contact.tags', 'messages')
                ->get();

            foreach ($conversations as $conversation) {
                $contact = $conversation->contact;
                if (!$contact) continue;

                $lastMessage = $conversation->messages()->latest()->first();
                if (!$lastMessage) continue;

                // Verificar dirección del último mensaje
                if (!$this->matchesDirection($automation, $lastMessage)) {
                    continue;
                }

                $hoursSinceLastMessage = $lastMessage->created_at->diffInHours(now());
                $textoEnviado = '';
                $tipoMensaje = 'text';
                $attachmentUrl = null;
                $mime = null;

                // Determinar si usar template o texto libre según ventana de 24h
                if ($hoursSinceLastMessage >= 24 && $automation->template_name) {
                    $templateData = $whatsapp->getTemplate($automation->template_name, $automation->language);
                    $realText = $automation->template_name; // fallback
                    if ($templateData) {
                        $bodyComponent = collect($templateData['components'] ?? [])->firstWhere('type', 'BODY');
                        if ($bodyComponent && isset($bodyComponent['text'])) {
                            $realText = $bodyComponent['text'];
                        }
                    }

                    $whatsapp->sendTemplate($contact->whatsapp_id, $automation->template_name, $automation->language);
                    $textoEnviado = $realText;
                } elseif ($automation->use_ia_for_message) {
                    $messages = $conversation->messages()
                        ->latest()
                        ->take($automation->ia_window_messages)
                        ->get()
                        ->reverse()
                        ->pluck('texto_cuerpo')
                        ->implode("\n");

                        $contactName = $contact->nombre_personalizado ?? $contact->nombre_whatsapp ?? 'Cliente';
                        $textoEnviado = $this->generateMessageWithIA($messages, $automation, $contactName);
                    if ($textoEnviado) {
                        $whatsapp->sendText($contact->whatsapp_id, $textoEnviado);
                    }
                } else {
                    if ($automation->message_text) {
                        $whatsapp->sendText($contact->whatsapp_id, $automation->message_text);
                        $textoEnviado = $automation->message_text;
                    }
                }

                // Enviar adjunto si existe
                if ($automation->attachment_path && Storage::disk('public')->exists($automation->attachment_path)) {
                    $attachmentUrl = asset('storage/' . $automation->attachment_path);
                    $mime = Storage::disk('public')->mimeType($automation->attachment_path);
                    if (str_contains($mime, 'image')) {
                        $whatsapp->sendImage($contact->whatsapp_id, $attachmentUrl);
                        $tipoMensaje = 'image';
                    } else {
                        $whatsapp->sendDocument($contact->whatsapp_id, $attachmentUrl, basename($automation->attachment_path));
                        $tipoMensaje = 'document';
                    }
                }

                // Guardar mensaje en BD y emitir eventos si se envió algo
                if ($textoEnviado || $attachmentUrl) {
                    $message = Message::create([
                        'conversation_id' => $conversation->id,
                        'contact_id'      => $contact->id,
                        'user_id'         => null,
                        'direccion'       => 'outgoing',
                        'tipo'            => $tipoMensaje,
                        'estado'          => 'sent',
                        'texto_cuerpo'    => $textoEnviado ?: 'Archivo adjunto',
                    ]);

                    // Si hay adjunto, guardarlo en message_attachments
                    if ($automation->attachment_path) {
                        \App\Models\MessageAttachment::create([
                            'message_id'      => $message->id,
                            'ruta_archivo'    => $automation->attachment_path,
                            'mime_type'       => $mime ?? 'application/octet-stream',
                            'tamano_bytes'    => Storage::disk('public')->size($automation->attachment_path),
                            'nombre_original' => basename($automation->attachment_path),
                        ]);
                    }

                    $attachmentData = null;
                    if ($automation->attachment_path) {
                        $attachmentData = [
                            'url'       => asset('storage/' . $automation->attachment_path),
                            'mime_type' => $mime ?? 'application/octet-stream',
                            'ruta'      => $automation->attachment_path,
                            'filename'  => basename($automation->attachment_path),
                        ];
                    }

                    $messageData = [
                        'id'               => $message->id,
                        'conversation_id'  => $message->conversation_id,
                        'texto_cuerpo'     => $message->texto_cuerpo,
                        'tipo'             => $message->tipo,
                        'direccion'        => $message->direccion,
                        'created_at'       => $message->created_at,
                        'attachment'       => $attachmentData,
                        'location'         => null,
                        'reply_to'         => null,
                        'urls'             => [],
                    ];

                    \App\Events\MessageSent::dispatch($messageData);

                    \App\Events\ConversationUpdated::dispatch([
                        'id'                         => $conversation->id,
                        'contact_name'               => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
                        'whatsapp_id'                => $contact->whatsapp_id,
                        'estado'                     => $conversation->estado,
                        'asignado_a'                 => $conversation->user ? $conversation->user->nombre : null,
                        'ultimo_agente'              => 'Sistema',
                        'ultimo_mensaje_agente_hace' => 'ahora',
                        'last_message'               => 'Sistema: ' . ($textoEnviado ?? 'Archivo'),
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
            }
        }

        $this->info('Automatizaciones procesadas correctamente.');
    }

    protected function matchesDirection($automation, $lastMessage): bool
    {
        if ($automation->last_message_direction === 'both') return true;
        if ($automation->last_message_direction === 'incoming' && $lastMessage->direccion === 'incoming') return true;
        if ($automation->last_message_direction === 'outgoing' && $lastMessage->direccion === 'outgoing') return true;
        return false;
    }

    protected function generateMessageWithIA($messagesText, $automation, $contactName = 'Cliente')
    {
        try {
            $aiSettings = \App\Models\AiSetting::first();

            $systemPrompt = $aiSettings->system_prompt ?? 'Eres un asistente de ventas amable y servicial.';

            $userCustomPrompt = $automation->ia_prompt 
                ?: ($automation->message_text ?: 'Genera un mensaje personalizado para retomar la conversación con este cliente.');

            $payload = [
                'messages'         => $messagesText,
                'contact_name'     => $contactName,
                'automation_name'  => $automation->name,
                'user_prompt'      => $userCustomPrompt,
                'system_prompt'    => $systemPrompt,
            ];

            $webhookUrl = config('services.ai.n8n_automations_webhook_url');
            $response = Http::timeout(30)->post($webhookUrl, $payload);

            if ($response->successful()) {
                $data = $response->json();

                if (isset($data[0]) && is_array($data[0])) {
                    $data = $data[0];
                }

                $reply = $data['reply_text'] ?? $automation->message_text;

                // Limpieza si viene como string JSON empaquetado
                if (is_string($reply) && str_starts_with(trim($reply), '{')) {
                    $decoded = json_decode($reply, true);
                    if (isset($decoded['reply_text'])) {
                        $reply = $decoded['reply_text'];
                    }
                }

                return $reply;
            }
        } catch (\Exception $e) {
            \Log::error('Error en IA de automatización: ' . $e->getMessage());
        }

        return $automation->message_text ?: '¡Hola! ¿Cómo podemos ayudarte hoy?';
    }
}