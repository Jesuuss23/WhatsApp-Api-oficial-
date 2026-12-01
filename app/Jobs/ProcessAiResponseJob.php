<?php

namespace App\Jobs;

use App\Models\AiAlert;
use App\Models\AiSetting;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tag;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiEngine;
use App\Services\Ai\AiException;
use App\Services\Ai\AiToolbox;
use App\Services\Ai\BotMessenger;
use App\Services\Ai\ConversationTranscript;
use App\Services\Ai\TurnContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Responde con la IA a los mensajes nuevos de una conversación.
 *
 * Se programa con unos segundos de espera por cada mensaje entrante; si al
 * ejecutarse ya llegó otro mensaje del cliente, no hace nada y deja que el
 * trabajo del último mensaje responda a todos juntos (una sola respuesta).
 */
class ProcessAiResponseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    private const MAX_BATCH = 10;

    private const MEDIA_WAIT_SECONDS = 90;

    public function __construct(public int $conversationId, public int $messageId) {}

    public function handle(AiEngine $engine, ConversationTranscript $transcript, BotMessenger $messenger): void
    {
        $settings = AiSetting::current();
        $conversation = Conversation::with('contact')->find($this->conversationId);

        if (! $conversation || ! $settings->is_global_active || $conversation->estado !== 'bot') {
            return;
        }

        // Llegó otro mensaje después: el trabajo de ese mensaje responderá a todos.
        if ($this->hasNewerIncoming()) {
            return;
        }

        // Espera a que el cliente deje de escribir: al menos «debounce» segundos desde su último mensaje.
        // (Con cola «sync» no hay cómo esperar: se responde al momento.)
        $quietFor = $this->secondsUntilQuiet($settings);
        if ($quietFor > 0 && ! $this->isSyncQueue()) {
            $this->release($quietFor);

            return;
        }

        $lock = Cache::lock("ai-conversation-{$conversation->id}", $this->timeout);
        if (! $lock->get()) {
            $this->release(5);

            return;
        }

        try {
            $batch = $this->pendingBatch();
            if ($batch->isEmpty()) {
                return;
            }

            // Una imagen o audio todavía descargándose: esperar un poco.
            if ($this->mediaStillDownloading($batch)) {
                $this->release(5);

                return;
            }

            if ($this->handoffByKeyword($conversation, $settings, $batch, $messenger)) {
                return;
            }

            if ($this->handoffByLimit($conversation, $settings, $batch, $messenger)) {
                return;
            }

            // Tope mensual de gasto alcanzado con la acción «pausar»: atiende un asesor.
            if (AiBudget::isPaused($settings)) {
                $this->handoff($conversation, $settings, $messenger, 'presupuesto_ia', 'media', $batch,
                    'La IA está pausada porque se llegó al tope de gasto del mes.', 'handoff', 'presupuesto');

                return;
            }

            $data = $transcript->build($conversation, $settings, $batch);
            $contact = $conversation->contact;

            $ctx = new TurnContext(
                conversation: $conversation,
                contactName: $contact->nombre_personalizado ?? $contact->nombre_whatsapp,
                contactPhone: $contact->phone(),
                latestImagePath: $data['image'],
                latestCustomerText: $data['text'],
                referral: $data['referral'],
            );

            try {
                $turn = $engine->run($settings, $data['messages'], $ctx, $batch->pluck('id')->all());
            } catch (AiException $e) {
                if ($e->transient && $this->attempts() < $this->tries) {
                    $this->release(20 * $this->attempts());

                    return;
                }
                $this->fallback($conversation, $settings, $messenger, $e->getMessage());

                return;
            } catch (\Throwable $e) {
                report($e);
                $this->fallback($conversation, $settings, $messenger, $e->getMessage());

                return;
            }

            // Mientras la IA pensaba el cliente siguió escribiendo: si esta respuesta no hizo nada más
            // (pedido, derivación, archivos), se descarta y el trabajo del último mensaje responde todo junto.
            if ($this->hasNewerIncoming() && ! $ctx->handedOff && $ctx->orderId === null && $ctx->events === [] && $ctx->outbound === []) {
                return;
            }

            if (filled($turn->reply)) {
                $messenger->text($conversation, $turn->reply, 'ai');
            }

            foreach ($ctx->outbound as $item) {
                $item['type'] === 'text'
                    ? $messenger->text($conversation, $item['text'], 'ai')
                    : $messenger->file($conversation, $item['type'], $item['path'], $item['filename'] ?? null, null, 'ai');
            }

            if ($ctx->handedOff) {
                $messenger->broadcastConversation($conversation);
            }
        } finally {
            $lock->release();
        }
    }

    /** Segundos que faltan para que pasen «debounce» segundos desde el último mensaje del cliente. */
    private function secondsUntilQuiet(AiSetting $settings): int
    {
        $last = Message::where('conversation_id', $this->conversationId)->where('direccion', 'incoming')->max('created_at');
        if (! $last || $settings->debounce_seconds <= 0) {
            return 0;
        }

        return max(0, (int) ceil(now()->diffInSeconds(\Illuminate\Support\Carbon::parse($last)->addSeconds($settings->debounce_seconds), false)));
    }

    private function isSyncQueue(): bool
    {
        return config('queue.connections.'.config('queue.default').'.driver') === 'sync' || $this->job === null;
    }

    private function hasNewerIncoming(): bool
    {
        return Message::where('conversation_id', $this->conversationId)
            ->where('direccion', 'incoming')
            ->where('id', '>', $this->messageId)
            ->exists();
    }

    /**
     * Mensajes del cliente que aún no tienen respuesta.
     *
     * @return Collection<int, Message>
     */
    private function pendingBatch(): Collection
    {
        $lastOutgoingId = Message::where('conversation_id', $this->conversationId)
            ->where('direccion', 'outgoing')
            ->max('id') ?? 0;

        return Message::with('attachments')
            ->where('conversation_id', $this->conversationId)
            ->where('direccion', 'incoming')
            ->where('id', '>', $lastOutgoingId)
            ->where('id', '<=', $this->messageId)
            ->orderByDesc('id')
            ->take(self::MAX_BATCH)
            ->get()
            ->reverse()
            ->values();
    }

    private function mediaStillDownloading(Collection $batch): bool
    {
        return $batch->contains(fn (Message $m) => in_array($m->tipo, ['image', 'audio', 'video', 'document'], true)
            && $m->attachments->isEmpty()
            && $m->created_at->gt(now()->subSeconds(self::MEDIA_WAIT_SECONDS)));
    }

    private function handoffByKeyword(Conversation $conversation, AiSetting $settings, Collection $batch, BotMessenger $messenger): bool
    {
        $text = ' '.AiToolbox::normalize($batch->pluck('texto_cuerpo')->filter()->implode(' ')).' ';

        $hit = collect($settings->handoffKeywords())
            ->map(fn ($k) => AiToolbox::normalize($k))
            ->filter()
            ->first(fn ($k) => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($k, '/').'(?![\p{L}\p{N}])/u', $text));

        if (! $hit) {
            return false;
        }

        $upset = in_array($hit, ['reclamo', 'queja', 'denuncia', 'estafa', 'libro de reclamaciones'], true);
        $this->handoff($conversation, $settings, $messenger, 'derivacion_humana', $upset ? 'alta' : 'media', $batch,
            "El cliente usó la palabra clave \"{$hit}\" y se derivó a un asesor.", 'handoff', $upset ? 'molesto' : 'pide_persona');

        return true;
    }

    private function handoffByLimit(Conversation $conversation, AiSetting $settings, Collection $batch, BotMessenger $messenger): bool
    {
        if (! $settings->max_ai_replies) {
            return false;
        }

        // Se cuentan solo los mensajes de la IA desde la última intervención de un asesor.
        $lastAgentId = Message::where('conversation_id', $conversation->id)
            ->where('origin', 'agent')
            ->max('id') ?? 0;

        $aiReplies = Message::where('conversation_id', $conversation->id)
            ->where('origin', 'ai')
            ->where('id', '>', $lastAgentId)
            ->count();

        if ($aiReplies < $settings->max_ai_replies) {
            return false;
        }

        $tag = Tag::firstOrCreate(['nombre' => 'Lead Frío'], ['color_hex' => '#E74C3C']);
        $conversation->contact->tags()->syncWithoutDetaching([$tag->id]);

        $this->handoff($conversation, $settings, $messenger, 'limite_intercambios', 'baja', $batch,
            "La IA llegó al límite de {$settings->max_ai_replies} mensajes sin cerrar la venta. Se etiquetó como Lead Frío.", 'handoff', 'sin_cierre');

        return true;
    }

    private function fallback(Conversation $conversation, AiSetting $settings, BotMessenger $messenger, string $error): void
    {
        Log::error("IA sin respuesta en la conversación {$conversation->id}: {$error}");

        $this->handoff($conversation, $settings, $messenger, 'error_ia', 'alta', $this->pendingBatch(),
            "La IA no pudo responder ({$error}). Atiende al cliente manualmente.", 'fallback', 'error_ia');
    }

    private function handoff(
        Conversation $conversation,
        AiSetting $settings,
        BotMessenger $messenger,
        string $type,
        string $severity,
        Collection $batch,
        string $context,
        string $messageKey = 'handoff',
        ?string $reason = null,
    ): void {
        $conversation->update(['estado' => 'humano']);

        AiAlert::create([
            'conversation_id' => $conversation->id,
            'type' => $type,
            'reason' => $reason,
            'severity' => $severity,
            'key_message' => $batch->pluck('texto_cuerpo')->filter()->implode("\n") ?: '[Mensaje sin texto]',
            'ai_context' => mb_substr($context, 0, 2000),
            'is_resolved' => false,
        ]);

        $text = $settings->systemMessage($messageKey);
        if ($text !== '') {
            $messenger->text($conversation, $text, 'system');
        } else {
            $messenger->broadcastConversation($conversation);
        }
    }
}
