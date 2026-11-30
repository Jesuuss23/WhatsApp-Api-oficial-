<?php

namespace App\Console\Commands;

use App\Models\Automation;
use App\Models\AutomationConversationProgress;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\WhatsAppService;
use Illuminate\Console\Command;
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
        $messenger = app(\App\Services\Ai\BotMessenger::class);

        $lastCustomerMessage = $conversation->messages()
            ->where('direccion', 'incoming')
            ->latest()
            ->first();

        $isWindowClosed = ! $lastCustomerMessage || $lastCustomerMessage->created_at->lt(now()->subDay());

        // Ventana de 24 h cerrada: solo se puede enviar una plantilla aprobada.
        if ($isWindowClosed) {
            if (empty($step->template_name)) {
                return false;
            }

            return $this->sendTemplate($conversation, $step, $whatsapp, $messenger);
        }

        $sent = false;

        if ($step->use_ia_for_message) {
            $text = $this->generateMessageWithIA($conversation, $step, $contact);
            if (filled($text)) {
                $messenger->text($conversation, $text, 'automation');
                $sent = true;
            }
        } elseif (! empty($step->message_text)) {
            $messenger->text($conversation, $step->message_text, 'automation');
            $sent = true;
        } elseif (! empty($step->template_name)) {
            $sent = $this->sendTemplate($conversation, $step, $whatsapp, $messenger);
        }

        if ($step->attachment_path && Storage::disk('public')->exists($step->attachment_path)) {
            $mime = Storage::disk('public')->mimeType($step->attachment_path) ?: '';
            $messenger->file(
                $conversation,
                str_starts_with($mime, 'image/') ? 'image' : 'document',
                $step->attachment_path,
                basename($step->attachment_path),
                null,
                'automation'
            );
            $sent = true;
        }

        return $sent;
    }

    protected function sendTemplate($conversation, $step, WhatsAppService $whatsapp, \App\Services\Ai\BotMessenger $messenger): bool
    {
        $language = $step->language ?: 'es';
        $text = $step->message_text ?: "Plantilla: {$step->template_name}";

        try {
            $template = $whatsapp->getTemplateByNameAndLanguage($step->template_name, $language);
            $body = collect($template['components'] ?? [])->firstWhere('type', 'BODY');
            if (! empty($body['text'])) {
                $text = $body['text'];
            }

            $result = $whatsapp->sendTemplate($conversation->contact->whatsapp_id, $step->template_name, $language);
        } catch (\Throwable $e) {
            \Log::warning("Automatización {$step->automation_id}: no se pudo enviar la plantilla {$step->template_name}: {$e->getMessage()}");

            return false;
        }

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'contact_id' => $conversation->contact_id,
            'meta_message_id' => $result['messages'][0]['id'] ?? null,
            'direccion' => 'outgoing',
            'origin' => 'automation',
            'tipo' => 'template',
            'estado' => 'sent',
            'sent_at' => now(),
            'texto_cuerpo' => $text,
        ]);

        \App\Events\MessageSent::dispatch(\App\Support\MessagePresenter::toArray($message));
        $messenger->broadcastConversation($conversation, $message);

        return true;
    }

    protected function generateMessageWithIA($conversation, $step, $contact): ?string
    {
        $settings = \App\Models\AiSetting::current();
        $history = $conversation->messages()
            ->latest('id')
            ->take($step->ia_window_messages ?: 10)
            ->get()
            ->reverse()
            ->map(fn ($m) => ($m->direccion === 'incoming' ? 'Cliente: ' : 'Nosotros: ').\App\Services\Ai\ConversationTranscript::describe($m))
            ->implode("\n");

        $name = $contact->nombre_personalizado ?? $contact->nombre_whatsapp ?? 'Cliente';
        $instruction = $step->ia_prompt ?: 'Escribe un mensaje breve y amable para retomar la conversación.';
        if ($step->message_text) {
            $instruction .= "\n\nMensaje base sugerido: ".$step->message_text;
        }

        $business = $settings->business_name ?: config('app.name');
        $system = "Eres {$settings->bot_name}, {$settings->bot_role} de {$business}. Escribes un único mensaje de WhatsApp en español de Perú, "
            .'corto (1 a 3 líneas), natural y sin inventar precios ni promociones. Responde solo con el texto del mensaje.';

        try {
            return app(\App\Services\Ai\AiEngine::class)->complete(
                $settings,
                $system,
                "Cliente: {$name}\nAutomatización: {$step->automation->name}\n\nÚltimos mensajes:\n{$history}\n\nInstrucción: {$instruction}",
                $conversation->id,
            ) ?: $step->message_text;
        } catch (\Throwable $e) {
            \Log::error('Error en IA de automatización: '.$e->getMessage());

            return $step->message_text;
        }
    }
}
