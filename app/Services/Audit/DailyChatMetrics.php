<?php

namespace App\Services\Audit;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DailyConversationSummary;
use App\Models\Message;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Métricas de cada chat en un día (hora de Lima), sin IA: quién habló, si hubo
 * intervención humana, tiempos de respuesta, pedidos y si quedó sin responder.
 * Solo chats con mensajes ese día, de las líneas oficiales: los números
 * personales de Evolution y los grupos quedan fuera.
 */
class DailyChatMetrics
{
    public const TZ = 'America/Lima';

    /** Un chat así de corto y sin respuesta del equipo no se manda a la IA. */
    public const TRIVIAL_CHARS = 25;

    /** @return array{0: Carbon, 1: Carbon} inicio y fin del día de Lima, en la zona horaria de la app */
    public static function bounds(string $date): array
    {
        $start = Carbon::parse($date, self::TZ)->startOfDay();
        $tz = config('app.timezone');

        return [$start->copy()->timezone($tz), $start->copy()->endOfDay()->timezone($tz)];
    }

    /** Ids de los chats con mensajes ese día. */
    public static function activeConversationIds(string $date): Collection
    {
        [$from, $to] = self::bounds($date);

        return Message::query()
            ->whereBetween('messages.created_at', [$from, $to])
            ->whereNotNull('messages.conversation_id')
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->join('contacts', 'contacts.id', '=', 'conversations.contact_id')
            ->whereNull('conversations.personal_account_id')
            ->where(fn ($q) => $q->whereNull('contacts.channel')->orWhere('contacts.channel', '!=', 'group'))
            ->distinct()
            ->orderBy('messages.conversation_id')
            ->pluck('messages.conversation_id');
    }

    /**
     * Calcula (o recalcula) las filas del día. Si un chat no tuvo mensajes nuevos
     * desde la última vez, conserva el resumen de la IA que ya tenía.
     *
     * @return int filas guardadas
     */
    public function build(string $date): int
    {
        $count = 0;
        foreach (self::activeConversationIds($date)->chunk(200) as $ids) {
            $conversations = Conversation::with('contact:id,channel')->whereIn('id', $ids)->get();
            foreach ($conversations as $conversation) {
                $this->buildOne($conversation, $date);
                $count++;
            }
        }

        return $count;
    }

    public function buildOne(Conversation $conversation, string $date): DailyConversationSummary
    {
        [$from, $to] = self::bounds($date);
        $messages = Message::where('conversation_id', $conversation->id)
            ->whereBetween('created_at', [$from, $to])
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'direccion', 'origin', 'user_id', 'tipo', 'texto_cuerpo', 'transcripcion', 'created_at']);

        $metrics = self::measure($messages);
        $orders = Order::where('conversation_id', $conversation->id)->whereBetween('created_at', [$from, $to]);
        $metrics['orders_created'] = (clone $orders)->count();
        $metrics['orders_amount'] = round((float) (clone $orders)->sum('total'), 2);
        $metrics['user_id'] ??= $conversation->user_id;
        $metrics['contact_id'] = $conversation->contact_id;
        $metrics['channel'] = $conversation->contact?->channel ?: 'whatsapp';

        $row = DailyConversationSummary::firstOrNew(['date' => $date, 'conversation_id' => $conversation->id]);
        $unchanged = $row->exists && (int) $row->last_message_id === (int) $metrics['last_message_id'] && in_array($row->ai_status, ['ok', 'skipped'], true);

        $row->fill($metrics);
        if (! $unchanged) {
            $trivial = self::trivialSummary($messages, $metrics);
            $row->fill($trivial
                ? ['ai_status' => 'skipped', 'summary' => $trivial['summary'], 'outcome' => $trivial['outcome'], 'sentiment' => 'neutral', 'topic' => null, 'reason' => null]
                : ['ai_status' => 'pending']);
        }
        $row->save();

        return $row;
    }

    /** Métricas de una lista de mensajes de un día, en orden. */
    public static function measure(Collection $messages): array
    {
        $isAgent = fn ($m) => $m->direccion === 'outgoing' && ($m->origin === 'agent' || ($m->origin === null && $m->user_id));
        $incoming = $messages->where('direccion', 'incoming');
        $agentMessages = $messages->filter($isAgent);

        $firstIn = $incoming->first();
        $firstReply = $firstIn ? $messages->first(fn ($m) => $m->direccion === 'outgoing' && $m->created_at->gte($firstIn->created_at) && $m->origin !== 'system') : null;
        $firstAgentReply = $firstIn ? $agentMessages->first(fn ($m) => $m->created_at->gte($firstIn->created_at)) : null;

        $byAgent = $agentMessages->whereNotNull('user_id')->countBy('user_id')->sortDesc();
        $last = $messages->last();

        return [
            'customer_messages' => $incoming->count(),
            'agent_messages' => $agentMessages->count(),
            'ai_messages' => $messages->where('direccion', 'outgoing')->where('origin', 'ai')->count(),
            'automation_messages' => $messages->where('direccion', 'outgoing')->whereIn('origin', ['automation', 'system'])->count(),
            'human_intervened' => $agentMessages->isNotEmpty(),
            'agent_ids' => $byAgent->keys()->map(fn ($id) => (int) $id)->values()->all(),
            'user_id' => $byAgent->keys()->first(),
            'first_response_seconds' => $firstReply ? (int) $firstIn->created_at->diffInSeconds($firstReply->created_at) : null,
            'first_agent_response_seconds' => $firstAgentReply ? (int) $firstIn->created_at->diffInSeconds($firstAgentReply->created_at) : null,
            'unanswered' => $last?->direccion === 'incoming',
            'last_message_id' => $last?->id,
        ];
    }

    /** Resumen fijo para un chat que no vale la pena mandar a la IA, o null. */
    public static function trivialSummary(Collection $messages, array $metrics): ?array
    {
        if ($metrics['customer_messages'] === 0) {
            return ['summary' => 'Solo mensajes enviados (campaña, automatización o seguimiento), sin respuesta del cliente ese día.', 'outcome' => 'sin_respuesta'];
        }
        if ($metrics['agent_messages'] > 0 || $metrics['ai_messages'] > 0 || $metrics['orders_created'] > 0) {
            return null;
        }
        $chars = $messages->where('direccion', 'incoming')->sum(fn ($m) => mb_strlen(trim((string) ($m->texto_cuerpo ?: $m->transcripcion))));
        if ($chars > self::TRIVIAL_CHARS) {
            return null;
        }

        return ['summary' => 'Mensaje corto del cliente (saludo, agradecimiento, sticker o archivo) sin conversación.', 'outcome' => $metrics['unanswered'] ? 'sin_respuesta' : 'consulta'];
    }
}
