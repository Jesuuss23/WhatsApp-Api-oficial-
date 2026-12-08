<?php

namespace App\Services\Flows;

use App\Jobs\ExecuteFlowRunJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Message;
use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Decide qué flujos arrancan ante cada evento del sistema.
 */
class FlowTriggers
{
    public function __construct(protected FlowEngine $engine) {}

    /**
     * Mensaje del cliente. Devuelve true si un flujo se hace cargo y la IA no debe responderlo.
     */
    public function incomingMessage(Message $message, bool $newConversation = false): bool
    {
        $conversation = $message->conversation;
        if (! $conversation) {
            return false;
        }

        // 1) Flujos que esperaban una respuesta de esta conversación.
        $waiting = FlowRun::where('conversation_id', $conversation->id)
            ->where('status', 'waiting')->where('waiting_for', 'reply')->with('flow', 'version')->get();

        $handled = false;
        foreach ($waiting as $run) {
            ExecuteFlowRunJob::dispatch($run->id, true, $message->id)->afterCommit();

            // La IA calla solo si el flujo continúa con esa respuesta.
            $graph = $run->resolveGraph();
            $node = $this->engine->node($graph, $run->current_node_id);
            $continues = $node && $this->engine->nextNode($graph, $node['id'], app(NodeExecutor::class)->resumeOutput($node, $run, $message));
            $handled = $handled || ($continues && ($run->flow?->pause_ai ?? true));
        }
        if ($waiting->isNotEmpty()) {
            return $handled;
        }

        // 2) Flujos que arrancan con este mensaje.
        $events = ['message_received', 'keyword'];
        if ($newConversation) {
            $events[] = 'conversation_started';
        }
        if ($message->referral_data) {
            $events[] = 'ad_referral';
        }

        foreach ($this->flows($events) as $flow) {
            $config = $flow->trigger_config ?? [];

            if (! $this->messageMatches($flow->trigger_type, $config, $message)) {
                continue;
            }

            $run = $this->engine->start($flow, $conversation, [
                'event' => $flow->trigger_type,
                'message_id' => $message->id,
                'message_text' => $message->texto_cuerpo,
                'referral' => $message->referral_data,
            ]);

            $handled = $handled || ($run && $flow->pause_ai);
        }

        return $handled;
    }

    private function messageMatches(string $type, array $config, Message $message): bool
    {
        $text = FlowContext::fold((string) $message->texto_cuerpo);

        return match ($type) {
            'keyword' => $this->keywordMatches($config, $text),
            'ad_referral' => blank($config['contains'] ?? null) || str_contains(
                FlowContext::fold(implode(' ', array_filter([
                    $message->referral_data['headline'] ?? null,
                    $message->referral_data['body'] ?? null,
                    $message->referral_data['source_id'] ?? null,
                ]))),
                FlowContext::fold((string) $config['contains'])
            ),
            default => true,
        };
    }

    private function keywordMatches(array $config, string $text): bool
    {
        if ($text === '') {
            return false;
        }

        foreach ((array) ($config['keywords'] ?? []) as $keyword) {
            $keyword = FlowContext::fold((string) $keyword);
            if ($keyword === '') {
                continue;
            }

            $hit = match ($config['match'] ?? 'contains') {
                'exact' => $text === $keyword,
                'starts' => str_starts_with($text, $keyword),
                // Palabra completa: "precio" coincide en "¿cuál es el precio?" pero no en "precioso".
                default => (bool) preg_match('/(?<![\p{L}\p{N}])'.preg_quote($keyword, '/').'(?![\p{L}\p{N}])/u', $text),
            };

            if ($hit) {
                return true;
            }
        }

        return false;
    }

    public function tagAdded(int $contactId, int $tagId): void
    {
        $flows = $this->flows(['tag_added'])->filter(fn (Flow $f) => in_array($tagId, array_map('intval', $f->trigger_config['tag_ids'] ?? []), true));
        if ($flows->isEmpty()) {
            return;
        }

        $conversation = $this->conversationFor($contactId);
        if (! $conversation) {
            return;
        }

        foreach ($flows as $flow) {
            $this->engine->start($flow, $conversation, ['event' => 'tag_added', 'tag_id' => $tagId]);
        }
    }

    public function orderChanged(Order $order): void
    {
        $conversation = $order->conversation_id ? Conversation::find($order->conversation_id) : null;
        if ($conversation?->personal_account_id) {
            // Pedido tomado en un chat de un número personal: el flujo usa el chat oficial del cliente.
            $conversation = Conversation::openFor($conversation->contact_id);
        }
        if (! $conversation) {
            return;
        }

        if ($order->wasChanged('status')) {
            foreach ($this->flows(['order_status']) as $flow) {
                if (in_array($order->status, (array) ($flow->trigger_config['statuses'] ?? []), true)) {
                    $this->engine->start($flow, $conversation, ['event' => 'order_status', 'order_id' => $order->id]);
                }
            }
        }

        if ($order->wasChanged('paid_at') && $order->paid_at && ! $order->getOriginal('paid_at')) {
            foreach ($this->flows(['payment_received']) as $flow) {
                $this->engine->start($flow, $conversation, ['event' => 'payment_received', 'order_id' => $order->id]);
            }
        }
    }

    // ------------------------------------------------------------------
    // Revisión periódica (cada minuto)
    // ------------------------------------------------------------------

    public function tick(): array
    {
        return [
            'resumed' => $this->resumeDue(),
            'inactivity' => $this->inactivity(),
            'tagged' => $this->existingTagged(),
            'scheduled' => $this->scheduled(),
        ];
    }

    /** Ejecuciones cuya espera ya terminó. */
    public function resumeDue(): int
    {
        $ids = FlowRun::where('status', 'waiting')->where('wait_until', '<=', now())->orderBy('wait_until')->limit(300)->pluck('id');
        foreach ($ids as $id) {
            ExecuteFlowRunJob::dispatch($id, true);
        }

        return $ids->count();
    }

    public function inactivity(): int
    {
        $started = 0;

        foreach ($this->flows(['inactivity']) as $flow) {
            $hours = max(1, (int) ($flow->trigger_config['hours'] ?? 24));
            $who = $flow->trigger_config['who'] ?? 'customer';
            $threshold = now()->subHours($hours);

            // Último mensaje de cada conversación dentro de una ventana de 24 h pasado el umbral.
            $lastIds = Message::where('created_at', '>', $threshold->copy()->subDay())
                ->groupBy('conversation_id')->selectRaw('max(id) as id')->pluck('id');

            $candidates = Message::whereIn('id', $lastIds)
                ->where('created_at', '<=', $threshold)
                ->when($who === 'customer', fn ($q) => $q->where('direccion', 'outgoing'))
                ->whereHas('conversation', fn ($q) => $q->where('estado', '!=', 'cerrada')->whereNull('personal_account_id'))
                ->limit(200)->get();

            foreach ($candidates as $last) {
                $already = FlowRun::where('flow_id', $flow->id)->where('conversation_id', $last->conversation_id)
                    ->where('created_at', '>=', $last->created_at)->exists();
                if (! $already && $this->engine->start($flow, $last->conversation, ['event' => 'inactivity'])) {
                    $started++;
                }
            }
        }

        return $started;
    }

    /** "Aplicar también a quienes ya tienen la etiqueta" (como hacían las automatizaciones). */
    public function existingTagged(): int
    {
        $started = 0;

        foreach ($this->flows(['tag_added']) as $flow) {
            $config = $flow->trigger_config ?? [];
            if (empty($config['include_existing']) || empty($config['tag_ids'])) {
                continue;
            }

            // Los flujos van solo por la línea oficial, nunca por un número personal.
            $conversations = Conversation::where('estado', '!=', 'cerrada')->whereNull('personal_account_id')
                ->whereHas('contact.tags', fn ($q) => $q->whereIn('tags.id', $config['tag_ids']))
                ->whereDoesntHave('flowRuns', fn ($q) => $q->where('flow_id', $flow->id)->where('is_test', false))
                ->limit(100)->get();

            foreach ($conversations as $conversation) {
                if ($this->engine->start($flow, $conversation, ['event' => 'tag_added'])) {
                    $started++;
                }
            }
        }

        return $started;
    }

    public function scheduled(): int
    {
        $started = 0;

        foreach ($this->flows(['scheduled']) as $flow) {
            $slot = $this->dueSlot($flow);
            if (! $slot) {
                continue;
            }

            // Se marca antes de enviar para que dos procesos no repitan el envío.
            $claimed = Flow::whereKey($flow->id)
                ->where(fn ($q) => $q->whereNull('last_scheduled_at')->orWhere('last_scheduled_at', '<', $slot))
                ->update(['last_scheduled_at' => now()]);
            if (! $claimed) {
                continue;
            }

            $limit = min((int) ($flow->trigger_config['max_contacts'] ?? 100), config('flows.limits.max_scheduled_audience'));
            $contactIds = DB::table('contact_tag')->whereIn('tag_id', (array) $flow->trigger_config['tag_ids'])
                ->distinct()->limit($limit)->pluck('contact_id');

            foreach ($contactIds as $contactId) {
                $conversation = $this->conversationFor((int) $contactId);
                if ($conversation && $this->engine->start($flow, $conversation, ['event' => 'scheduled'])) {
                    $started++;
                }
            }

            if (($flow->trigger_config['mode'] ?? 'once') === 'once') {
                $flow->update(['status' => 'paused']);
            }
        }

        return $started;
    }

    /** Momento programado que toca ahora (se tolera hasta 2 h de atraso). */
    public function dueSlot(Flow $flow): ?Carbon
    {
        $c = $flow->trigger_config ?? [];
        $tz = config('flows.timezone');
        $now = now($tz);

        if (($c['mode'] ?? 'once') === 'once') {
            $slot = ! empty($c['at']) ? Carbon::parse($c['at'], $tz) : null;
        } else {
            [$h, $m] = array_map('intval', explode(':', ($c['time'] ?? '09:00').':0'));
            $slot = $now->copy()->setTime($h, $m);
            if (($c['mode'] ?? null) === 'weekly' && ! in_array($now->isoWeekday(), array_map('intval', (array) ($c['days'] ?? [])), true)) {
                return null;
            }
        }

        if (! $slot || $slot->gt($now) || $slot->lt($now->copy()->subHours(2))) {
            return null;
        }
        if ($flow->last_scheduled_at && $flow->last_scheduled_at->gte($slot)) {
            return null;
        }

        // En la zona horaria con que se guardan las fechas: se compara con last_scheduled_at en SQL.
        return $slot->timezone(config('app.timezone'));
    }

    // ------------------------------------------------------------------

    /** @return Collection<int, Flow> */
    private function flows(array $types): Collection
    {
        return Flow::active()->whereIn('trigger_type', $types)->with('publishedVersion')->orderBy('id')->get();
    }

    private function conversationFor(int $contactId): ?Conversation
    {
        return Conversation::openFor($contactId)
            ?? (Contact::find($contactId) ? Conversation::where('contact_id', $contactId)->whereNull('personal_account_id')->latest('id')->first() : null);
    }
}
