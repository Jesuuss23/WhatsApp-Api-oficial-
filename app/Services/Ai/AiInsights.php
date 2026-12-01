<?php

namespace App\Services\Ai;

use App\Models\AiAlert;
use App\Models\AiTurn;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Rendimiento de la IA: embudo por conversación (IA contra asesor), conversión
 * semanal, motivos de derivación y de pérdida, y costo por venta.
 *
 * Etapas: saludo (se le respondió) → cotización (se le dio un precio) → pedido →
 * pago → entrega. Un precio cuenta como cotización cuando un mensaje enviado lleva
 * «S/ <monto>» o la conversación ya tiene pedido.
 */
class AiInsights
{
    public const STAGES = [
        'saludo' => 'Saludo',
        'cotizacion' => 'Cotización',
        'pedido' => 'Pedido',
        'pago' => 'Pago',
        'entrega' => 'Entrega',
    ];

    public const PAID = ['aprobado_delivery', 'en_ruta', 'entregado'];

    public const VOID = ['cancelado', 'rechazado'];

    /** Motivos de pérdida además de los de derivación. */
    public const LOSS_REASONS = AiAlert::REASONS + ['sin_respuesta' => 'Dejó de responder'];

    private const PRICE_WORDS = ['caro', 'carisimo', 'descuento', 'rebaja', 'mas barato', 'muy elevado', 'precio alto', 'oferta', 'promocion', 'lo dejo', 'otro dia'];

    private const UPSET_WORDS = ['estafa', 'pesimo', 'molesto', 'molesta', 'reclamo', 'queja', 'mal servicio', 'nunca llego', 'denuncia', 'indignado', 'demora'];

    private const MAX_LOST = 1000;

    public function report(int $days): array
    {
        $from = now('America/Lima')->subDays($days - 1)->startOfDay()->timezone(config('app.timezone'));

        $aiConvs = AiTurn::where('is_simulation', false)->where('created_at', '>=', $from)
            ->whereNotNull('conversation_id')->distinct()->pluck('conversation_id')->flip();
        $agentConvs = Message::where('direccion', 'outgoing')->where('origin', 'agent')->where('created_at', '>=', $from)
            ->distinct()->pluck('conversation_id')->flip();
        $quotes = Message::where('direccion', 'outgoing')->where('created_at', '>=', $from)
            ->whereIn('origin', ['ai', 'agent'])->where('texto_cuerpo', 'like', '%S/%')
            ->get(['conversation_id', 'origin', 'texto_cuerpo'])
            ->filter(fn ($m) => preg_match('/S\/\s?\d/', (string) $m->texto_cuerpo))
            ->groupBy('origin')->map(fn ($g) => $g->pluck('conversation_id')->unique()->flip());
        $orders = Order::where('created_at', '>=', $from)->whereNotNull('conversation_id')
            ->get(['id', 'conversation_id', 'seller_type', 'status', 'total']);

        $handoffs = AiAlert::whereIn('type', AiAlert::HANDOFF_TYPES)->where('created_at', '>=', $from)
            ->get(['id', 'conversation_id', 'type', 'reason', 'ai_context', 'created_at']);

        $funnels = [
            'ia' => $this->funnel($aiConvs, $quotes['ai'] ?? collect(), $orders->where('seller_type', 'ia')),
            'asesor' => $this->funnel($agentConvs, $quotes['agent'] ?? collect(), $orders->where('seller_type', '!=', 'ia')),
        ];

        // Lo que la IA pasó a un asesor y cuánto de eso terminó en venta del equipo.
        $handedConvs = $handoffs->whereIn('type', ['derivacion_humana', 'limite_intercambios', 'error_ia', 'presupuesto_ia'])
            ->pluck('conversation_id')->filter()->unique();
        $rescued = $orders->where('seller_type', '!=', 'ia')->whereNotIn('status', self::VOID)
            ->whereIn('conversation_id', $handedConvs)->pluck('conversation_id')->unique()->count();

        $aiCost = (float) AiTurn::where('created_at', '>=', $from)->sum('cost');
        $aiSales = $orders->where('seller_type', 'ia')->whereNotIn('status', self::VOID);

        return [
            'days' => $days,
            'funnels' => $funnels,
            'weekly' => $this->weekly(8),
            'handoff_reasons' => $this->handoffReasons($handoffs),
            'loss_reasons' => $this->lossReasons($aiConvs, $orders, $handoffs, $from),
            'handoff' => [
                'total' => $handedConvs->count(),
                'rescued' => $rescued,
            ],
            'cost' => [
                'total' => round($aiCost, 4),
                'sales' => $aiSales->count(),
                'revenue' => round((float) $aiSales->sum('total'), 2),
                'per_sale' => $aiSales->count() ? round($aiCost / $aiSales->count(), 4) : null,
                'per_conversation' => $aiConvs->count() ? round($aiCost / $aiConvs->count(), 4) : null,
            ],
        ];
    }

    /** Etapa a la que llegó una conversación (para la ficha del cliente). */
    public static function stageFor(Conversation $conversation): array
    {
        $order = Order::where('conversation_id', $conversation->id)->whereNotIn('status', self::VOID)->latest('id')->first();
        if ($order) {
            $stage = $order->status === 'entregado' ? 'entrega' : (in_array($order->status, self::PAID, true) ? 'pago' : 'pedido');

            return ['stage' => $stage, 'label' => self::STAGES[$stage], 'by' => $order->seller_type === 'ia' ? 'ia' : 'asesor'];
        }

        $quote = Message::where('conversation_id', $conversation->id)->where('direccion', 'outgoing')
            ->whereIn('origin', ['ai', 'agent'])->where('texto_cuerpo', 'like', '%S/%')->latest('id')->first();
        if ($quote && preg_match('/S\/\s?\d/', (string) $quote->texto_cuerpo)) {
            return ['stage' => 'cotizacion', 'label' => self::STAGES['cotizacion'], 'by' => $quote->origin === 'ai' ? 'ia' : 'asesor'];
        }

        $reply = Message::where('conversation_id', $conversation->id)->where('direccion', 'outgoing')
            ->whereIn('origin', ['ai', 'agent'])->latest('id')->first();

        return $reply
            ? ['stage' => 'saludo', 'label' => self::STAGES['saludo'], 'by' => $reply->origin === 'ai' ? 'ia' : 'asesor']
            : ['stage' => null, 'label' => 'Sin responder', 'by' => null];
    }

    private function funnel(Collection $attended, Collection $quoted, Collection $orders): array
    {
        $ordered = $orders->pluck('conversation_id')->unique()->flip();
        $paid = $orders->whereIn('status', self::PAID)->pluck('conversation_id')->unique()->flip();
        $delivered = $orders->where('status', 'entregado')->pluck('conversation_id')->unique()->flip();
        $quotedAll = $quoted->union($ordered);

        $counts = [
            'saludo' => $attended->union($ordered)->count(),
            'cotizacion' => $quotedAll->count(),
            'pedido' => $ordered->count(),
            'pago' => $paid->count(),
            'entrega' => $delivered->count(),
        ];
        $top = max(1, $counts['saludo']);

        return collect(self::STAGES)->map(fn ($label, $key) => [
            'key' => $key,
            'label' => $label,
            'count' => $counts[$key],
            'percent' => (int) round($counts[$key] / $top * 100),
        ])->values()->all();
    }

    /** Conversión de la IA por semana (lunes a domingo, hora de Lima). */
    private function weekly(int $weeks): array
    {
        $start = now('America/Lima')->startOfWeek()->subWeeks($weeks - 1);
        $from = $start->copy()->timezone(config('app.timezone'));

        $buckets = [];
        for ($i = 0; $i < $weeks; $i++) {
            $w = $start->copy()->addWeeks($i);
            $buckets[$w->format('Y-m-d')] = ['week' => $w->format('Y-m-d'), 'label' => $w->locale('es')->isoFormat('D MMM'), 'handled' => 0, 'won' => 0, 'cost' => 0.0, 'rate' => null];
        }
        $weekOf = fn ($ts) => Carbon::parse($ts, config('app.timezone'))->timezone('America/Lima')->startOfWeek()->format('Y-m-d');

        $handled = [];
        AiTurn::where('is_simulation', false)->where('created_at', '>=', $from)->whereNotNull('conversation_id')
            ->selectRaw('conversation_id, MIN(created_at) as first_at, SUM(cost) as cost')
            ->groupByRaw('conversation_id, DATE(created_at)')
            ->get()
            ->each(function ($row) use (&$buckets, &$handled, $weekOf) {
                $week = $weekOf($row->first_at);
                if (! isset($buckets[$week])) {
                    return;
                }
                $buckets[$week]['cost'] += (float) $row->cost;
                $handled[$week][$row->conversation_id] = true;
            });

        Order::where('seller_type', 'ia')->where('created_at', '>=', $from)->whereNotIn('status', self::VOID)
            ->whereNotNull('conversation_id')->get(['conversation_id', 'created_at'])
            ->groupBy(fn ($o) => $weekOf($o->created_at->toDateTimeString()))
            ->each(function ($group, $week) use (&$buckets) {
                if (isset($buckets[$week])) {
                    $buckets[$week]['won'] = $group->pluck('conversation_id')->unique()->count();
                }
            });

        foreach ($buckets as $week => &$b) {
            $b['handled'] = count($handled[$week] ?? []);
            $b['rate'] = $b['handled'] ? (int) round($b['won'] / $b['handled'] * 100) : null;
            $b['cost'] = round($b['cost'], 4);
            $b['cost_per_sale'] = $b['won'] ? round($b['cost'] / $b['won'], 4) : null;
        }

        return array_values($buckets);
    }

    private function handoffReasons(Collection $handoffs): array
    {
        return $this->tally($handoffs->map(fn (AiAlert $a) => $a->reason ?: self::legacyReason($a)), AiAlert::REASONS);
    }

    /**
     * Conversaciones que atendió la IA, sin pedido de nadie y sin actividad en las
     * últimas 24 horas. El motivo sale de la derivación, de lo que devolvieron las
     * herramientas (sin cobertura, agotado) o de lo que escribió el cliente.
     */
    private function lossReasons(Collection $aiConvs, Collection $orders, Collection $handoffs, Carbon $from): array
    {
        $withOrder = $orders->pluck('conversation_id')->unique()->flip();
        $quietSince = now()->subDay();

        $lost = Conversation::whereIn('id', $aiConvs->keys()->diff($withOrder->keys())->take(self::MAX_LOST * 2)->all())
            ->whereDoesntHave('messages', fn ($q) => $q->where('created_at', '>=', $quietSince))
            ->orderByDesc('id')->limit(self::MAX_LOST)->pluck('id');

        if ($lost->isEmpty()) {
            return ['total' => 0, 'items' => []];
        }

        $byHandoff = $handoffs->whereIn('conversation_id', $lost)->whereNotIn('type', ['pago_revision'])
            ->sortBy('created_at')->groupBy('conversation_id')
            ->map(fn ($g) => $g->last()->reason ?: self::legacyReason($g->last()));

        $tools = AiTurn::whereIn('conversation_id', $lost)->where('is_simulation', false)->where('created_at', '>=', $from)
            ->get(['conversation_id', 'tool_calls'])->groupBy('conversation_id');

        $texts = Message::whereIn('conversation_id', $lost)->where('direccion', 'incoming')->where('created_at', '>=', $from)
            ->whereNotNull('texto_cuerpo')->get(['conversation_id', 'texto_cuerpo'])->groupBy('conversation_id')
            ->map(fn ($g) => ' '.AiToolbox::normalize($g->pluck('texto_cuerpo')->implode(' ')).' ');

        $reasons = $lost->map(function ($id) use ($byHandoff, $tools, $texts) {
            if (isset($byHandoff[$id]) && $byHandoff[$id] !== 'pago') {
                return $byHandoff[$id];
            }

            $calls = collect($tools[$id] ?? [])->flatMap(fn ($t) => $t->tool_calls ?? []);
            $text = $texts[$id] ?? '';

            if (self::mentions($text, self::UPSET_WORDS)) {
                return 'molesto';
            }
            if ($calls->contains(fn ($c) => ($c['name'] ?? '') === 'consultar_delivery' && ($c['result']['cobertura'] ?? null) === false)) {
                return 'sin_cobertura';
            }
            if ($calls->contains(fn ($c) => self::outOfStock($c))) {
                return 'sin_stock';
            }
            if (self::mentions($text, self::PRICE_WORDS)) {
                return 'precio';
            }

            return 'sin_respuesta';
        });

        return ['total' => $lost->count()] + ['items' => $this->tally($reasons, self::LOSS_REASONS)['items']];
    }

    private static function outOfStock(array $call): bool
    {
        $result = $call['result'] ?? [];
        if (($call['name'] ?? '') === 'registrar_pedido') {
            return str_contains(AiToolbox::normalize((string) ($result['error'] ?? '')), 'stock')
                || str_contains(AiToolbox::normalize((string) ($result['error'] ?? '')), 'disponible');
        }
        if (($call['name'] ?? '') === 'buscar_productos') {
            $products = collect($result['productos'] ?? []);

            return $products->isNotEmpty() && $products->every(fn ($p) => ($p['disponible'] ?? true) === false);
        }

        return false;
    }

    private static function mentions(string $normalized, array $words): bool
    {
        foreach ($words as $w) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($w, '/').'(?![\p{L}\p{N}])/u', $normalized)) {
                return true;
            }
        }

        return false;
    }

    /** Alertas de antes de este plan, sin motivo guardado. */
    public static function legacyReason(AiAlert $alert): string
    {
        return match ($alert->type) {
            'limite_intercambios' => 'sin_cierre',
            'error_ia' => 'error_ia',
            'pago_revision' => 'pago',
            'presupuesto_ia' => 'presupuesto',
            default => (function () use ($alert) {
                $text = ' '.AiToolbox::normalize((string) $alert->ai_context).' ';

                return match (true) {
                    self::mentions($text, ['precio', 'caro', 'descuento', 'rebaja']) => 'precio',
                    self::mentions($text, ['cobertura', 'delivery', 'distrito', 'zona']) => 'sin_cobertura',
                    self::mentions($text, ['stock', 'agotado', 'disponible']) => 'sin_stock',
                    self::mentions($text, self::UPSET_WORDS) => 'molesto',
                    self::mentions($text, ['asesor', 'humano', 'persona', 'hablar con']) => 'pide_persona',
                    default => 'otro',
                };
            })(),
        };
    }

    private function tally(Collection $reasons, array $labels): array
    {
        $total = $reasons->count();

        return [
            'total' => $total,
            'items' => $reasons->countBy()->sortDesc()->map(fn ($count, $key) => [
                'key' => $key,
                'label' => $labels[$key] ?? $key,
                'count' => $count,
                'percent' => $total ? (int) round($count / $total * 100) : 0,
            ])->values()->all(),
        ];
    }
}
