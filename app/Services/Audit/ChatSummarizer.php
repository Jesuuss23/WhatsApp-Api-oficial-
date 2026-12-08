<?php

namespace App\Services\Audit;

use App\Models\AiSetting;
use App\Models\AuditSetting;
use App\Models\DailyConversationSummary;
use App\Models\Message;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiEngine;
use Illuminate\Support\Collection;

/**
 * Resume con IA los chats del día que lo necesitan. Para gastar poco:
 * - solo los mensajes de ese día, más el resumen anterior del mismo chat;
 * - texto compacto (audios por su transcripción, archivos como [imagen]);
 * - varios chats cortos en una sola llamada, con respuesta en JSON;
 * - el modelo económico de los ajustes y el tope de gasto de la IA.
 */
class ChatSummarizer
{
    public const MESSAGE_CHARS = 500;

    /** Tope de texto por llamada, sumando todos los chats del lote. */
    public const REQUEST_CHARS = 24000;

    public const SYSTEM = <<<'TXT'
Eres un auditor de atención al cliente de una empresa que vende por WhatsApp. Recibes los mensajes de UN día de varios chats.
Para cada chat devuelve un objeto con:
- "id": el número del chat tal como viene.
- "topic": tema principal en pocas palabras (máximo 8).
- "reason": motivo de contacto en 1 a 3 palabras en minúscula (por ejemplo: "precio", "pedido nuevo", "estado de pedido", "reclamo", "delivery", "pago", "información").
- "sentiment": "positivo", "neutral" o "negativo", según cómo terminó el cliente.
- "outcome": "venta", "resuelto", "pendiente", "reclamo", "consulta" o "sin_respuesta".
- "summary": 1 a 3 frases en español: qué pidió el cliente, qué se hizo y qué quedó pendiente. Nombra al asesor si intervino.
Responde SOLO con un arreglo JSON, sin texto antes ni después.
TXT;

    public function __construct(private AiEngine $engine) {}

    /**
     * @return array{summarized: int, skipped: int, errors: int, paused: bool}
     */
    public function summarize(string $date): array
    {
        $result = ['summarized' => 0, 'skipped' => 0, 'errors' => 0, 'paused' => false];
        $settings = AuditSetting::current();
        $ai = $settings->aiSettings();

        $pending = DailyConversationSummary::where('date', $date)->whereIn('ai_status', ['pending', 'error', 'budget'])->orderBy('id');

        if (! $settings->summaries_enabled || blank($ai->resolvedApiKey())) {
            $result['skipped'] = (clone $pending)->update(['ai_status' => 'off']);

            return $result;
        }

        $pending->chunkById(100, function (Collection $rows) use ($date, $settings, $ai, &$result) {
            $items = $rows->map(fn ($row) => ['row' => $row, 'text' => $this->transcript($row, $date, $settings->max_chars_per_chat)]);

            foreach ($this->batches($items, max(1, $settings->chats_per_request)) as $batch) {
                if (AiBudget::isPaused(AiSetting::current())) {
                    DailyConversationSummary::whereIn('id', collect($batch)->pluck('row.id'))->update(['ai_status' => 'budget']);
                    $result['paused'] = true;

                    return false;
                }
                $this->summarizeBatch($batch, $ai, $result);
            }
        });

        return $result;
    }

    /** Agrupa chats hasta N por llamada sin pasar el tope de texto. */
    private function batches(Collection $items, int $perRequest): array
    {
        $batches = [];
        $current = [];
        $chars = 0;
        foreach ($items as $item) {
            $len = mb_strlen($item['text']);
            if ($current && (count($current) >= $perRequest || $chars + $len > self::REQUEST_CHARS)) {
                $batches[] = $current;
                $current = [];
                $chars = 0;
            }
            $current[] = $item;
            $chars += $len;
        }
        if ($current) {
            $batches[] = $current;
        }

        return $batches;
    }

    private function summarizeBatch(array $batch, AiSetting $ai, array &$result): void
    {
        $prompt = collect($batch)->map(fn ($i) => "### Chat {$i['row']->id}\n{$i['text']}")->implode("\n\n");
        $ai = clone $ai;
        $ai->max_output_tokens = max(600, 220 * count($batch));
        $ai->temperature = 0.2;
        $before = \App\Models\AiTurn::max('id') ?? 0;

        try {
            $reply = $this->engine->complete($ai, self::SYSTEM, $prompt);
            $parsed = collect(self::parse($reply))->keyBy(fn ($r) => (string) ($r['id'] ?? ''));
        } catch (\Throwable $e) {
            report($e);
            DailyConversationSummary::whereIn('id', collect($batch)->pluck('row.id'))->update(['ai_status' => 'error']);
            $result['errors'] += count($batch);

            return;
        }

        // El gasto de la llamada se reparte entre los chats del lote.
        $turn = \App\Models\AiTurn::where('id', '>', $before)->latest('id')->first();
        $share = fn ($v) => (int) round(((int) $v) / count($batch));

        foreach ($batch as $item) {
            $row = $item['row'];
            $data = $parsed[(string) $row->id] ?? null;
            if (! $data || blank($data['summary'] ?? null)) {
                $row->update(['ai_status' => 'error']);
                $result['errors']++;

                continue;
            }
            $row->update([
                'topic' => self::clip($data['topic'] ?? null, 120),
                'reason' => self::clip(mb_strtolower((string) ($data['reason'] ?? '')), 60),
                'sentiment' => array_key_exists($data['sentiment'] ?? '', DailyConversationSummary::SENTIMENTS) ? $data['sentiment'] : 'neutral',
                'outcome' => array_key_exists($data['outcome'] ?? '', DailyConversationSummary::OUTCOMES) ? $data['outcome'] : 'consulta',
                'summary' => self::clip($data['summary'], 1000),
                'ai_status' => 'ok',
                'input_tokens' => $share($turn?->input_tokens),
                'output_tokens' => $share($turn?->output_tokens),
                'cost' => $turn ? round((float) $turn->cost / count($batch), 6) : 0,
            ]);
            $result['summarized']++;
        }
    }

    /** Texto compacto de los mensajes del día, con el resumen anterior como contexto. */
    public function transcript(DailyConversationSummary $row, string $date, int $maxChars = 6000): string
    {
        [$from, $to] = DailyChatMetrics::bounds($date);
        $messages = Message::where('conversation_id', $row->conversation_id)
            ->whereBetween('created_at', [$from, $to])
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'direccion', 'origin', 'user_id', 'tipo', 'texto_cuerpo', 'transcripcion', 'created_at']);
        $names = User::whereIn('id', $messages->pluck('user_id')->filter()->unique())->pluck('nombre', 'id');

        $lines = $messages->map(function ($m) use ($names) {
            $who = match (true) {
                $m->direccion === 'incoming' => 'Cliente',
                $m->origin === 'ai' => 'IA',
                in_array($m->origin, ['automation', 'system'], true) => 'Automático',
                default => 'Asesor'.($m->user_id && isset($names[$m->user_id]) ? ' '.$names[$m->user_id] : ''),
            };

            return '['.$m->created_at->timezone(DailyChatMetrics::TZ)->format('H:i').'] '.$who.': '.self::body($m);
        });

        $text = $lines->implode("\n");
        if (mb_strlen($text) > $maxChars) {
            // Se conserva el comienzo y, sobre todo, el final (cómo quedó el chat).
            $head = (int) ($maxChars * 0.3);
            $text = mb_substr($text, 0, $head)."\n[…]\n".mb_substr($text, -($maxChars - $head));
        }

        $previous = DailyConversationSummary::where('conversation_id', $row->conversation_id)
            ->where('date', '<', $date)->whereNotNull('summary')->orderByDesc('date')->value('summary');

        return ($previous ? 'Resumen del día anterior: '.self::clip($previous, 300)."\n" : '').$text;
    }

    private static function body($m): string
    {
        $text = trim((string) $m->texto_cuerpo);
        $label = match ($m->tipo) {
            'text', null => null,
            'audio', 'voice' => $m->transcripcion ? null : '[audio]',
            'image' => '[imagen]',
            'video' => '[video]',
            'document' => '[documento]',
            'sticker' => '[sticker]',
            'location' => '[ubicación]',
            default => '['.$m->tipo.']',
        };
        if (in_array($m->tipo, ['audio', 'voice'], true) && $m->transcripcion) {
            $text = '(audio) '.trim($m->transcripcion);
        }

        return self::clip(trim(($label ? $label.' ' : '').$text), self::MESSAGE_CHARS) ?? '';
    }

    /** Saca el arreglo JSON de la respuesta aunque venga con texto o bloque de código alrededor. */
    public static function parse(string $reply): array
    {
        $start = strpos($reply, '[');
        $end = strrpos($reply, ']');
        if ($start === false || $end === false || $end < $start) {
            return [];
        }
        $data = json_decode(substr($reply, $start, $end - $start + 1), true);

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    private static function clip(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
