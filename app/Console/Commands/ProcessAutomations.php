<?php

namespace App\Console\Commands;

use App\Models\Automation;
use App\Models\AutomationConversationProgress;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\WhatsAppService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class ProcessAutomations extends Command
{
    // 👇 Ahora acepta un {id} opcional para ejecución manual de UNA automatización puntual
    protected $signature = 'automations:process {id?}';
    protected $description = 'Procesa automatizaciones de mensajes basadas en tags con soporte de secuencias';

public function handle()
    {
        $automationId = $this->argument('id');

        $query = Automation::where('is_active', true)->with('steps');

        if ($automationId) {
            $query->where('id', $automationId);
        }

        $automations = $query->get();
        $whatsapp = app(WhatsAppService::class);

        foreach ($automations as $automation) {
            // 💡 Ejecutar SIEMPRE el procesador para que evalúe los delays individuales de los pasos en progreso.
            $this->processAutomation($automation, $whatsapp);

            // Actualizar la última verificación general
            $automation->update(['last_run_at' => now()]);
        }

        if ($this->output) {
            $this->info('Automatizaciones procesadas correctamente.');
        }
    }

protected function processAutomation(Automation $automation, WhatsAppService $whatsapp): void
    {
        $tagIds = $automation->tag_ids;
        if (empty($tagIds)) return;

        $conversations = Conversation::where('estado', '!=', 'cerrada')
            ->where('estado', '!=', 'bot')
            ->whereHas('contact.tags', fn($q) => $q->whereIn('tags.id', $tagIds))
            ->with(['contact.tags', 'messages' => fn($q) => $q->latest()])
            ->get();

        foreach ($conversations as $conversation) {
            $contact = $conversation->contact;
            if (!$contact) continue;

            $progress = AutomationConversationProgress::firstOrCreate(
                ['automation_id' => $automation->id, 'conversation_id' => $conversation->id],
                ['last_step_order' => 0]
            );

            $lastStepOrder = $progress->last_step_order;
            $lastSentAt = $progress->last_sent_at;

            // Secuencia completada o cancelada (-1)
            if ($lastStepOrder === -1) continue;

            // 💡 SI ES UN CLIENTE NUEVO (Paso 0) -> Respetar la Frecuencia de la Automatización
            if ($lastStepOrder === 0 && $lastSentAt) {
                if ($lastSentAt->diffInMinutes(now()) < $automation->frequency_minutes) {
                    continue;
                }
            }

            $lastMessage = $conversation->messages->first();

            // Evaluar stop_on_response
            if ($lastStepOrder > 0 && $lastSentAt && $lastMessage) {
                $lastSentStep = $automation->steps->firstWhere('step_order', $lastStepOrder);
                $shouldStopOnResponse = $lastSentStep?->stop_on_response ?? true;

                if (
                    $shouldStopOnResponse
                    && $lastMessage->direccion === 'incoming'
                    && $lastMessage->created_at->gt($lastSentAt)
                ) {
                    $progress->update([
                        'last_step_order' => -1,
                        'cancelled_at'    => now(),
                    ]);
                    continue;
                }
            }

            $steps = $automation->steps->sortBy('step_order')->values();
            if ($steps->isEmpty()) continue;

            $nextStep = null;

            if ($lastStepOrder === 0) {
                $nextStep = $steps->first();
            } else {
                $currentStepIndex = $steps->search(fn($step) => $step->step_order === $lastStepOrder);

                if ($currentStepIndex !== false) {
                    $nextStep = $steps->get($currentStepIndex + 1);

                    // 💡 EVALUAR EL DELAY PROPIO DEL SIGUIENTE PASO
                    if ($nextStep && $lastSentAt) {
                        $minutesPassed = $lastSentAt->diffInMinutes(now());
                        if ($minutesPassed < $nextStep->delay_minutes) {
                            continue; // Aún no cumple los X minutos fijados para el siguiente nodo
                        }
                    }
                }
            }

            if (!$nextStep) {
                $progress->update([
                    'last_step_order' => -1,
                    'cancelled_at'    => now(),
                ]);
                continue;
            }

            // Ejecutar envío del paso
            $sentSuccess = $this->sendStep($automation, $conversation, $nextStep, $whatsapp, $contact);

            if ($sentSuccess) {
                $progress->update([
                    'last_step_order' => $nextStep->step_order,
                    'last_sent_at'    => now(),
                ]);
            }
        }
    }

protected function sendStep($automation, $conversation, $step, $whatsapp, $contact): bool
    {
        $textoEnviado = '';
        $tipoMensaje = 'text';
        $attachmentUrl = null;
        $mime = null;

        // 1. Obtener el último mensaje del CLIENTE (incoming)
        $lastCustomerMessage = $conversation->messages()
            ->where('direccion', 'incoming')
            ->latest()
            ->first();

        $hoursSinceLastCustomerMessage = $lastCustomerMessage 
            ? $lastCustomerMessage->created_at->diffInHours(now()) 
            : 999;

        $isWindowClosed = $hoursSinceLastCustomerMessage >= 24;

        // 💡 REGLA 1: Si la ventana está CERRADA (>= 24h) y hay Template, enviar ÚNICAMENTE el Template
        if ($isWindowClosed && !empty($step->template_name)) {
            
            $templateData = $whatsapp->getTemplateByNameAndLanguage($step->template_name, $step->language ?: 'es');
            $realText = $step->message_text ?: "Plantilla: {$step->template_name}";

            if ($templateData && isset($templateData['components'])) {
                $bodyComponent = collect($templateData['components'])->firstWhere('type', 'BODY');
                if ($bodyComponent && isset($bodyComponent['text'])) {
                    $realText = $bodyComponent['text'];
                }
            }

            // Enviar plantilla estática por Meta API
            $whatsapp->sendTemplate(
                $contact->whatsapp_id,
                $step->template_name,
                $step->language ?: 'es'
            );
            
            $textoEnviado = $realText;

        // 💡 REGLA 2: Si la ventana está ABIERTA (< 24h), procesar Mensaje Libre / IA + Adjunto opcional
        } else {

            // Opción A: Usar IA
            if ($step->use_ia_for_message) {
                $messages = $conversation->messages()
                    ->latest()
                    ->take($step->ia_window_messages ?? 10)
                    ->get()
                    ->reverse()
                    ->pluck('texto_cuerpo')
                    ->implode("\n");

                $contactName = $contact->nombre_personalizado ?? $contact->nombre_whatsapp ?? 'Cliente';
                $textoEnviado = $this->generateMessageWithIA($messages, $step, $contactName);
                
                if ($textoEnviado) {
                    $whatsapp->sendText($contact->whatsapp_id, $textoEnviado);
                }

            // Opción B: Texto Personalizado
            } elseif (!empty($step->message_text)) {
                $whatsapp->sendText($contact->whatsapp_id, $step->message_text);
                $textoEnviado = $step->message_text;

            // Opción C: Fallback si no hay texto pero sí template
            } elseif (!empty($step->template_name)) {
                $whatsapp->sendTemplate(
                    $contact->whatsapp_id,
                    $step->template_name,
                    $step->language ?: 'es'
                );
                $textoEnviado = "Plantilla: {$step->template_name}";
            }

            // ⚠️ EL ADJUNTO SOLO SE ENVÍA SI NO SE FORZÓ UNA PLANTILLA DE 24H
            if ($step->attachment_path && Storage::disk('public')->exists($step->attachment_path)) {
                $attachmentUrl = asset('storage/' . $step->attachment_path);
                $mime = Storage::disk('public')->mimeType($step->attachment_path);
                if (str_contains($mime, 'image')) {
                    $whatsapp->sendImage($contact->whatsapp_id, $attachmentUrl);
                    $tipoMensaje = 'image';
                } else {
                    $whatsapp->sendDocument($contact->whatsapp_id, $attachmentUrl, basename($step->attachment_path));
                    $tipoMensaje = 'document';
                }
            }
        }

        // Guardar mensaje en BD y emitir por WebSockets al Dashboard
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

            if ($attachmentUrl && $step->attachment_path) {
                \App\Models\MessageAttachment::create([
                    'message_id'      => $message->id,
                    'ruta_archivo'    => $step->attachment_path,
                    'mime_type'       => $mime ?? 'application/octet-stream',
                    'tamano_bytes'    => Storage::disk('public')->size($step->attachment_path),
                    'nombre_original' => basename($step->attachment_path),
                ]);
            }

            $attachmentData = null;
            if ($attachmentUrl && $step->attachment_path) {
                $attachmentData = [
                    'url'       => asset('storage/' . $step->attachment_path),
                    'mime_type' => $mime ?? 'application/octet-stream',
                    'ruta'      => $step->attachment_path,
                    'filename'  => basename($step->attachment_path),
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

            return true;
        }

        return false;
    }

    protected function generateMessageWithIA($messagesText, $step, $contactName = 'Cliente')
    {
        try {
            $aiSettings = \App\Models\AiSetting::first();
            $systemPrompt = $aiSettings->system_prompt ?? 'Eres un asistente de ventas amable y servicial.';
            $userCustomPrompt = $step->ia_prompt ?: ($step->message_text ?: 'Genera un mensaje personalizado para retomar la conversación.');

            if ($step->message_text) {
                $userCustomPrompt .= "\n\nMensaje base sugerido: " . $step->message_text;
            }

            $payload = [
                'messages'         => $messagesText,
                'contact_name'     => $contactName,
                'automation_name'  => $step->automation->name ?? 'Automatización',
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
                return $data['reply_text'] ?? $step->message_text;
            }
        } catch (\Exception $e) {
            \Log::error('Error en IA de automatización: ' . $e->getMessage());
        }

        return $step->message_text;
    }
}