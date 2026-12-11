<?php

namespace App\Services\Audit;

use App\Models\AgentDailyMetric;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\DailyConversationSummary;
use App\Models\Message;
use App\Models\Order;
use App\Models\PeriodSummary;
use App\Models\User;
use App\Support\ConversationPresenter;
use Illuminate\Support\Carbon;

/**
 * Herramientas de solo lectura del asistente de auditoría. Leen datos ya
 * resumidos (resúmenes diarios, fotos por operador, informes) y devuelven
 * pocas filas, así la respuesta es rápida y barata. Nada de Evolution.
 */
class AuditToolbox
{
    public const MAX_ROWS = 40;

    /** Mensajes reales: pocos chats y pocos mensajes por chat, recortados. */
    public const MAX_CHATS = 6;

    public const MESSAGES_PER_CHAT = 30;

    public const MESSAGE_CHARS = 300;

    public function __construct(private AgentMetricsService $metrics, private ?User $user = null) {}

    public function forUser(User $user): self
    {
        return new self($this->metrics, $user);
    }

    public static function definitions(): array
    {
        $range = [
            'desde' => ['type' => 'string', 'description' => 'Fecha inicial YYYY-MM-DD (hora de Lima).'],
            'hasta' => ['type' => 'string', 'description' => 'Fecha final YYYY-MM-DD, incluida.'],
        ];
        $operator = ['operador_id' => ['type' => 'integer', 'description' => 'Id del operador (ver la lista de operadores). Omitir para todo el equipo.']];

        return [
            [
                'name' => 'metricas_operadores',
                'description' => 'Métricas por operador en un rango: chats atendidos, mensajes, primera respuesta (segundos, promedio y mediana), chats sin responder, pedidos, ventas, llamadas y sentimiento de los clientes.',
                'parameters' => ['type' => 'object', 'properties' => $range + $operator, 'required' => ['desde', 'hasta']],
            ],
            [
                'name' => 'resumenes_diarios',
                'description' => 'Resúmenes diarios de chats (uno por chat y día) con cliente, operador, motivo, resultado, sentimiento y resumen. Filtra para traer solo lo necesario; los problemas salen primero.',
                'parameters' => ['type' => 'object', 'properties' => $range + $operator + [
                    'sentimiento' => ['type' => 'string', 'enum' => array_keys(DailyConversationSummary::SENTIMENTS)],
                    'resultado' => ['type' => 'string', 'enum' => array_keys(DailyConversationSummary::OUTCOMES)],
                    'motivo' => ['type' => 'string', 'description' => 'Palabra del motivo o tema, por ejemplo "delivery".'],
                    'solo_con_asesor' => ['type' => 'boolean'],
                    'limite' => ['type' => 'integer', 'description' => 'Máximo de filas (hasta 40).'],
                ], 'required' => ['desde', 'hasta']],
            ],
            [
                'name' => 'motivos_frecuentes',
                'description' => 'Conteo de motivos de contacto, resultados y sentimientos en un rango. Útil para "qué reclamos se repitieron".',
                'parameters' => ['type' => 'object', 'properties' => $range + $operator, 'required' => ['desde', 'hasta']],
            ],
            [
                'name' => 'resumenes_llamadas',
                'description' => 'Llamadas de un rango con resultado, duración, agente y resumen (si se grabaron y resumieron).',
                'parameters' => ['type' => 'object', 'properties' => $range + $operator + [
                    'resultado' => ['type' => 'string', 'enum' => ['answered', 'missed', 'voicemail', 'forwarded', 'failed']],
                ], 'required' => ['desde', 'hasta']],
            ],
            [
                'name' => 'pendientes',
                'description' => 'Lo que está pendiente ahora: chats cuyo último mensaje es del cliente sin respuesta, pedidos abiertos y llamadas perdidas o buzones de voz de los últimos 3 días.',
                'parameters' => ['type' => 'object', 'properties' => $operator],
            ],
            [
                'name' => 'compromisos',
                'description' => 'Compromisos acordados en auditorías anteriores, con responsable, fecha límite y estado. Úsala para revisar si se cumplió lo acordado.',
                'parameters' => ['type' => 'object', 'properties' => $operator + [
                    'estado' => ['type' => 'string', 'enum' => ['pending', 'done', 'dropped', 'todos']],
                ]],
            ],
            [
                'name' => 'mensajes_chats',
                'description' => 'Texto real de los chats: lo que escribió el cliente, el operador y el bot, en orden. Úsala para juzgar el trato, la cortesía, el tono o si una respuesta fue adecuada, y para revisar un chat concreto. Con operador_id trae los chats donde ese operador escribió en el rango (los problemáticos primero).',
                'parameters' => ['type' => 'object', 'properties' => $range + $operator + [
                    'chat_id' => ['type' => 'integer', 'description' => 'Un chat concreto (chat_id de resumenes_diarios o pendientes).'],
                    'solo_problemas' => ['type' => 'boolean', 'description' => 'Solo chats con reclamo, sentimiento negativo o sin respuesta.'],
                    'limite' => ['type' => 'integer', 'description' => 'Cuántos chats (hasta '.self::MAX_CHATS.').'],
                ], 'required' => ['desde', 'hasta']],
            ],
            [
                'name' => 'informes_periodo',
                'description' => 'Informes semanales o mensuales ya redactados, del equipo o de un operador.',
                'parameters' => ['type' => 'object', 'properties' => $operator + [
                    'periodo' => ['type' => 'string', 'enum' => ['week', 'month']],
                    'limite' => ['type' => 'integer', 'description' => 'Cuántos informes (hasta 6).'],
                ], 'required' => ['periodo']],
            ],
        ];
    }

    /** Operadores que trabajaron en los últimos 120 días (para el prompt del asistente). */
    public static function operators(): array
    {
        $ids = AgentDailyMetric::where('date', '>=', now(DailyChatMetrics::TZ)->subDays(120)->toDateString())->distinct()->pluck('user_id');

        return User::whereIn('id', $ids)->orderBy('nombre')->get(['id', 'nombre', 'apellido'])
            ->map(fn ($u) => ['id' => $u->id, 'nombre' => trim($u->nombre.' '.$u->apellido)])->all();
    }

    public function execute(string $name, array $args): array
    {
        try {
            return match ($name) {
                'metricas_operadores' => $this->operatorMetrics($args),
                'resumenes_diarios' => $this->dailySummaries($args),
                'motivos_frecuentes' => $this->reasons($args),
                'resumenes_llamadas' => $this->calls($args),
                'pendientes' => $this->pending($args),
                'informes_periodo' => $this->periods($args),
                'compromisos' => $this->commitments($args),
                'mensajes_chats' => $this->chatMessages($args),
                default => ['error' => "Herramienta desconocida: {$name}"],
            };
        } catch (\Throwable $e) {
            report($e);

            return ['error' => 'No se pudo consultar: '.mb_substr($e->getMessage(), 0, 200)];
        }
    }

    private function operatorMetrics(array $a): array
    {
        [$from, $to] = self::range($a);

        return ['desde' => $from, 'hasta' => $to, 'operadores' => $this->metrics->range($from, $to, self::operator($a))->all()];
    }

    private function dailySummaries(array $a): array
    {
        [$from, $to] = self::range($a);
        $limit = min(self::MAX_ROWS, max(1, (int) ($a['limite'] ?? 25)));
        $q = DailyConversationSummary::with(['contact:id,whatsapp_id,nombre_whatsapp,nombre_personalizado', 'user:id,nombre'])
            ->whereBetween('date', [$from, $to])
            ->when(self::operator($a), fn ($q, $u) => $q->where('user_id', $u))
            ->when($a['sentimiento'] ?? null, fn ($q, $v) => $q->where('sentiment', $v))
            ->when($a['resultado'] ?? null, fn ($q, $v) => $q->where('outcome', $v))
            ->when($a['motivo'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('reason', 'like', "%{$v}%")->orWhere('topic', 'like', "%{$v}%")))
            ->when($a['solo_con_asesor'] ?? false, fn ($q) => $q->where('human_intervened', true));
        $total = (clone $q)->count();

        $rows = $q->orderByRaw("CASE WHEN sentiment = 'negativo' THEN 0 WHEN outcome IN ('reclamo','pendiente','sin_respuesta') THEN 1 ELSE 2 END")
            ->orderByDesc('date')->limit($limit)->get()
            ->map(fn ($r) => [
                'fecha' => $r->date,
                'chat_id' => $r->conversation_id,
                'cliente' => $r->contact ? ConversationPresenter::contactName($r->contact) : null,
                'operador' => $r->user?->nombre,
                'intervino_asesor' => $r->human_intervened,
                'primera_respuesta_seg' => $r->first_agent_response_seconds ?? $r->first_response_seconds,
                'sin_responder' => $r->unanswered,
                'pedidos' => $r->orders_created,
                'motivo' => $r->reason,
                'tema' => $r->topic,
                'resultado' => $r->outcome,
                'sentimiento' => $r->sentiment,
                'resumen' => $r->summary,
            ]);

        return ['total' => $total, 'mostrados' => $rows->count(), 'filas' => $rows->all()];
    }

    private function reasons(array $a): array
    {
        [$from, $to] = self::range($a);
        $base = DailyConversationSummary::whereBetween('date', [$from, $to])->when(self::operator($a), fn ($q, $u) => $q->where('user_id', $u));
        $count = fn (string $col, int $limit = 12) => (clone $base)->whereNotNull($col)->selectRaw("{$col} as k, COUNT(*) as total")
            ->groupBy($col)->orderByDesc('total')->limit($limit)->pluck('total', 'k')->map(fn ($v) => (int) $v)->all();

        return [
            'desde' => $from, 'hasta' => $to,
            'chats' => (clone $base)->count(),
            'motivos' => $count('reason'),
            'resultados' => $count('outcome'),
            'sentimientos' => $count('sentiment'),
        ];
    }

    private function calls(array $a): array
    {
        [$from, $to] = self::range($a);
        [$start] = DailyChatMetrics::bounds($from);
        [, $end] = DailyChatMetrics::bounds($to);
        $q = Call::with(['user:id,nombre', 'contact:id,whatsapp_id,nombre_whatsapp,nombre_personalizado'])
            ->whereBetween('started_at', [$start, $end])
            ->when(self::operator($a), fn ($q, $u) => $q->where('user_id', $u))
            ->when($a['resultado'] ?? null, fn ($q, $v) => $q->where('outcome', $v));
        $total = (clone $q)->count();
        $byOutcome = (clone $q)->selectRaw('outcome, COUNT(*) as total')->groupBy('outcome')->pluck('total', 'outcome')->map(fn ($v) => (int) $v)->all();
        $canListen = $this->user?->can('calls.recordings') ?? false;

        $rows = $q->latest('started_at')->limit(self::MAX_ROWS)->get()->map(fn (Call $c) => [
            'fecha' => $c->started_at?->timezone(DailyChatMetrics::TZ)->format('Y-m-d H:i'),
            'direccion' => $c->direction,
            'cliente' => $c->contact ? ConversationPresenter::contactName($c->contact) : $c->from,
            'agente' => $c->user?->nombre,
            'resultado' => $c->outcome,
            'conversacion_seg' => $c->talk_seconds,
            // Los resúmenes de grabaciones solo para quien puede escucharlas.
            'resumen' => $canListen || ($this->user && $c->user_id === $this->user->id) ? $c->summary : null,
        ]);

        return ['total' => $total, 'por_resultado' => $byOutcome, 'filas' => $rows->all()];
    }

    private function pending(array $a): array
    {
        $operator = self::operator($a);
        $since = now()->subDays(3);

        $chats = Conversation::query()
            ->with(['contact:id,whatsapp_id,nombre_whatsapp,nombre_personalizado', 'user:id,nombre'])
            ->whereNull('personal_account_id')->where('estado', '!=', 'cerrada')
            ->when($operator, fn ($q, $u) => $q->where('user_id', $u))
            ->whereHas('messages', fn ($q) => $q->where('created_at', '>=', $since))
            ->latest('updated_at')->limit(200)->get()
            ->filter(function (Conversation $c) {
                $last = Message::where('conversation_id', $c->id)->latest('id')->first(['direccion', 'created_at']);
                $c->setAttribute('last_in', $last?->direccion === 'incoming' ? $last->created_at : null);

                return $c->last_in !== null;
            })
            ->sortBy('last_in')->take(20)
            ->map(fn (Conversation $c) => [
                'chat_id' => $c->id,
                'cliente' => ConversationPresenter::contactName($c->contact),
                'asignado' => $c->user?->nombre,
                'esperando_desde' => $c->last_in->timezone(DailyChatMetrics::TZ)->format('Y-m-d H:i'),
            ])->values();

        $orders = Order::whereNotIn('status', ['entregado', 'cancelado', 'rechazado'])
            ->when($operator, fn ($q, $u) => $q->where('user_id', $u))
            ->with('user:id,nombre')->oldest()->limit(20)->get()
            ->map(fn (Order $o) => ['pedido' => $o->id, 'cliente' => $o->client_name, 'estado' => $o->status, 'total' => (float) $o->total, 'vendedor' => $o->user?->nombre, 'creado' => $o->created_at?->timezone(DailyChatMetrics::TZ)->format('Y-m-d H:i')]);

        $calls = Call::whereIn('outcome', ['missed', 'voicemail'])->where('started_at', '>=', $since)
            ->with('contact:id,whatsapp_id,nombre_whatsapp,nombre_personalizado')->latest('started_at')->limit(20)->get()
            ->map(fn (Call $c) => ['fecha' => $c->started_at?->timezone(DailyChatMetrics::TZ)->format('Y-m-d H:i'), 'cliente' => $c->contact ? ConversationPresenter::contactName($c->contact) : $c->from, 'resultado' => $c->outcome]);

        return ['chats_sin_responder' => $chats->all(), 'pedidos_abiertos' => $orders->all(), 'llamadas_perdidas' => $calls->all()];
    }

    private function periods(array $a): array
    {
        $limit = min(6, max(1, (int) ($a['limite'] ?? 2)));

        return ['informes' => PeriodSummary::where('period', $a['periodo'] ?? 'week')
            ->where('user_id', self::operator($a))
            ->orderByDesc('period_start')->limit($limit)->get()
            ->map(fn (PeriodSummary $p) => [
                'desde' => $p->period_start, 'hasta' => $p->period_end,
                'metricas' => $p->metrics, 'motivos' => $p->top_reasons, 'informe' => $p->summary,
            ])->all()];
    }

    private function commitments(array $a): array
    {
        $status = $a['estado'] ?? 'pending';
        $rows = \App\Models\AuditCommitment::with(['user:id,nombre', 'audit:id,title,closed_at'])
            ->when(self::operator($a), fn ($q, $u) => $q->where('user_id', $u))
            ->when($status !== 'todos', fn ($q) => $q->where('status', $status))
            ->latest('id')->limit(self::MAX_ROWS)->get()
            ->map(fn (\App\Models\AuditCommitment $c) => [
                'id' => $c->id,
                'responsable' => $c->user?->nombre,
                'compromiso' => $c->description,
                'fecha_limite' => $c->due_date,
                'vencido' => $c->isOverdue(),
                'estado' => $c->status,
                'nota' => $c->review_note,
                'auditoria' => $c->audit?->title,
            ]);

        return ['compromisos' => $rows->all()];
    }

    /**
     * Mensajes reales de los chats de la línea oficial (nunca de números
     * personales ni grupos), del rango en hora de Lima.
     */
    private function chatMessages(array $a): array
    {
        [$from, $to] = self::range($a);
        $start = Carbon::parse($from, DailyChatMetrics::TZ)->startOfDay()->utc();
        $end = Carbon::parse($to, DailyChatMetrics::TZ)->endOfDay()->utc();
        $limit = min(self::MAX_CHATS, max(1, (int) ($a['limite'] ?? 4)));
        $operator = self::operator($a);

        $official = fn ($q) => $q->whereNull('conversations.personal_account_id')
            ->whereHas('contact', fn ($c) => $c->whereNull('channel')->orWhere('channel', '!=', 'group'));

        if (! empty($a['chat_id'])) {
            $ids = Conversation::query()->whereKey((int) $a['chat_id'])->where($official)->pluck('id');
        } else {
            $active = Message::query()->whereBetween('created_at', [$start, $end])->whereNull('personal_account_id')
                ->when($operator, fn ($q, $u) => $q->where('user_id', $u)->where('direccion', 'outgoing'))
                ->select('conversation_id');
            $q = Conversation::query()->where($official)->whereIn('id', $active);
            $problems = DailyConversationSummary::whereBetween('date', [$from, $to])
                ->when($operator, fn ($w, $u) => $w->where('user_id', $u))
                ->where(fn ($w) => $w->where('sentiment', 'negativo')->orWhereIn('outcome', ['reclamo', 'sin_respuesta', 'pendiente'])->orWhere('unanswered', true))
                ->pluck('conversation_id')->unique();
            if ($a['solo_problemas'] ?? false) {
                $q->whereIn('id', $problems);
            }
            $ids = $q->pluck('id')->sortBy(fn ($id) => $problems->contains($id) ? 0 : 1)->take($limit)->values();
        }

        $names = User::whereIn('id', Message::whereIn('conversation_id', $ids)->whereNotNull('user_id')->distinct()->pluck('user_id'))->pluck('nombre', 'id');
        $chats = Conversation::with('contact:id,whatsapp_id,nombre_whatsapp,nombre_personalizado')->whereIn('id', $ids)->get()
            ->sortBy(fn ($c) => $ids->search($c->id))
            ->map(function (Conversation $c) use ($start, $end, $names) {
                $messages = Message::where('conversation_id', $c->id)->whereBetween('created_at', [$start, $end])->whereNull('personal_account_id')
                    ->orderByDesc('id')->limit(self::MESSAGES_PER_CHAT)->get(['id', 'direccion', 'origin', 'user_id', 'tipo', 'texto_cuerpo', 'transcripcion', 'created_at'])
                    ->reverse()->map(fn (Message $m) => [
                        'hora' => $m->created_at?->timezone(DailyChatMetrics::TZ)->format('d/m H:i'),
                        'de' => $m->direccion === 'incoming' ? 'cliente'
                            : ($m->user_id ? ($names[$m->user_id] ?? 'operador') : ($m->origin === 'ai' ? 'bot' : ($m->origin ?: 'sistema'))),
                        'texto' => mb_strimwidth(trim((string) ($m->texto_cuerpo ?: $m->transcripcion)) ?: '['.$m->tipo.']', 0, self::MESSAGE_CHARS, '…'),
                    ])->values();

                return [
                    'chat_id' => $c->id,
                    'cliente' => $c->contact ? ConversationPresenter::contactName($c->contact) : null,
                    'mensajes' => $messages->all(),
                ];
            })->filter(fn ($chat) => $chat['mensajes'] !== [])->values();

        return ['desde' => $from, 'hasta' => $to, 'chats' => $chats->all(),
            'nota' => $chats->isEmpty() ? 'No hay mensajes en ese rango.' : 'Solo los últimos '.self::MESSAGES_PER_CHAT.' mensajes de cada chat en el rango.'];
    }

    /** @return array{0: string, 1: string} */
    private static function range(array $a): array
    {
        $today = now(DailyChatMetrics::TZ)->toDateString();
        $parse = fn ($v, $fallback) => rescue(fn () => Carbon::createFromFormat('Y-m-d', (string) $v)->toDateString(), $fallback, false);
        $to = $parse($a['hasta'] ?? null, $today);
        $from = $parse($a['desde'] ?? null, Carbon::parse($to)->subDays(6)->toDateString());

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    private static function operator(array $a): ?int
    {
        return isset($a['operador_id']) && (int) $a['operador_id'] > 0 ? (int) $a['operador_id'] : null;
    }
}
