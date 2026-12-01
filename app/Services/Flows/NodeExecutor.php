<?php

namespace App\Services\Flows;

use App\Jobs\ProcessAiResponseJob;
use App\Models\AiSetting;
use App\Models\Conversation;
use App\Models\CulqiSetting;
use App\Models\FlowRun;
use App\Models\Message;
use App\Models\Order;
use App\Models\Role;
use App\Models\Tag;
use App\Models\User;
use App\Services\Ai\AiEngine;
use App\Services\Ai\BotMessenger;
use App\Services\Ai\ConversationTranscript;
use App\Services\Alerts\AlertService;
use App\Services\Payments\PaymentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Ejecuta un nodo concreto. Cada método devuelve por qué salida continúa.
 */
class NodeExecutor
{
    public function __construct(
        protected BotMessenger $messenger,
        protected AlertService $alerts,
    ) {}

    public function run(array $node, FlowRun $run, Conversation $conversation, array $ctx): NodeResult
    {
        $data = $node['data'] ?? [];

        return match ($node['type']) {
            'send_text' => $this->sendText($data, $run, $conversation, $ctx),
            'send_template' => $this->sendTemplate($data, $conversation, $ctx),
            'send_media' => $this->sendMedia($data, $conversation, $ctx),
            'send_buttons' => $this->sendInteractive($node, $run, $conversation, $ctx, 'button'),
            'send_list' => $this->sendInteractive($node, $run, $conversation, $ctx, 'list'),
            'ai_reply' => $this->aiReply($data, $conversation, $ctx),
            'wait' => $this->wait($data),
            'add_tag', 'remove_tag' => $this->tag($node['type'], $data, $conversation),
            'assign_agent' => $this->assign($data, $conversation),
            'set_status' => $this->setStatus($data, $conversation),
            'create_alert' => $this->alert($data, $run, $conversation, $ctx),
            'payment_link' => $this->paymentLink($data, $conversation, $ctx),
            'http_request' => $this->http($data, $run, $ctx),
            'condition' => $this->condition($data, $ctx),
            'switch' => $this->switch($data, $ctx),
            'set_variable' => $this->setVariable($data, $run, $ctx),
            'business_hours' => $this->businessHours($data),
            default => NodeResult::fail('Tipo de nodo no soportado.'),
        };
    }

    /**
     * Salida al reanudar un nodo que esperaba: por respuesta del cliente o por tiempo.
     */
    public function resumeOutput(array $node, FlowRun $run, ?Message $reply): string
    {
        if (! $reply) {
            return ($node['type'] === 'wait' && ($node['data']['mode'] ?? 'duration') !== 'reply') ? 'next' : 'timeout';
        }

        if ($node['type'] === 'wait') {
            return 'reply';
        }

        $items = $node['type'] === 'send_buttons' ? ($node['data']['buttons'] ?? []) : ($node['data']['rows'] ?? []);
        $prefix = "f{$run->id}:";

        if ($reply->interactive_reply_id && str_starts_with($reply->interactive_reply_id, $prefix)) {
            $id = substr($reply->interactive_reply_id, strlen($prefix));
            if (collect($items)->contains(fn ($i) => (string) ($i['id'] ?? '') === $id)) {
                return $id;
            }
        }

        // El cliente escribió el texto del botón en vez de tocarlo.
        $typed = FlowContext::fold((string) $reply->texto_cuerpo);
        foreach ($items as $item) {
            if ($typed !== '' && FlowContext::fold((string) ($item['title'] ?? '')) === $typed) {
                return (string) $item['id'];
            }
        }

        return 'other';
    }

    // ------------------------------------------------------------------
    // Envíos
    // ------------------------------------------------------------------

    public static function windowOpen(Conversation $conversation): bool
    {
        $last = Message::where('conversation_id', $conversation->id)
            ->where('direccion', 'incoming')->latest('id')->value('created_at');

        return $last && now()->subDay()->lt($last);
    }

    private function sendText(array $d, FlowRun $run, Conversation $conversation, array $ctx): NodeResult
    {
        $text = trim(FlowContext::render($d['text'] ?? '', $ctx));
        if ($text === '') {
            return NodeResult::fail('El mensaje quedó vacío.');
        }

        if (! self::windowOpen($conversation)) {
            if (filled($d['fallback_template'] ?? null)) {
                return $this->sendTemplate(['name' => $d['fallback_template'], 'language' => $d['fallback_language'] ?? 'es'], $conversation, $ctx);
            }

            return NodeResult::fail('Pasaron más de 24 h desde el último mensaje del cliente: WhatsApp solo permite enviar una plantilla.');
        }

        $this->messenger->text($conversation, $text, 'automation');

        return NodeResult::next(Str::limit($text, 120), 1);
    }

    private function sendTemplate(array $d, Conversation $conversation, array $ctx): NodeResult
    {
        $params = array_values(array_map(fn ($p) => FlowContext::render((string) $p, $ctx), (array) ($d['params'] ?? [])));
        $name = (string) $d['name'];

        $this->messenger->send($conversation, [
            'type' => 'template',
            'text' => filled($d['preview'] ?? null) ? FlowContext::render($d['preview'], $ctx) : "Plantilla: {$name}",
            'template' => ['name' => $name, 'language' => $d['language'] ?? 'es', 'params' => $params],
        ], 'automation');

        return NodeResult::next("Plantilla {$name}", 1);
    }

    private function sendMedia(array $d, Conversation $conversation, array $ctx): NodeResult
    {
        if (! self::windowOpen($conversation)) {
            return NodeResult::fail('Ventana de 24 h cerrada: no se pueden enviar archivos.');
        }

        $type = in_array($d['media_type'] ?? null, ['image', 'document', 'video'], true) ? $d['media_type'] : 'image';
        $caption = filled($d['caption'] ?? null) ? FlowContext::render($d['caption'], $ctx) : null;

        if (filled($d['path'] ?? null)) {
            if (! Storage::disk('public')->exists($d['path'])) {
                return NodeResult::fail('El archivo del nodo ya no existe.');
            }
            $this->messenger->file($conversation, $type, $d['path'], $d['filename'] ?? null, $caption, 'automation');
        } else {
            $this->messenger->send($conversation, [
                'type' => $type,
                'media_url' => $d['url'],
                'caption' => $caption,
                'filename' => $d['filename'] ?? null,
            ], 'automation');
        }

        return NodeResult::next($d['filename'] ?? basename((string) ($d['path'] ?? $d['url'])), 1);
    }

    private function sendInteractive(array $node, FlowRun $run, Conversation $conversation, array $ctx, string $kind): NodeResult
    {
        $d = $node['data'] ?? [];
        if (! self::windowOpen($conversation)) {
            return NodeResult::fail('Ventana de 24 h cerrada: los botones y listas solo se pueden enviar si el cliente escribió en las últimas 24 h.');
        }

        $text = FlowContext::render($d['text'] ?? '', $ctx);
        $prefix = "f{$run->id}:";

        if ($kind === 'button') {
            $action = ['buttons' => collect($d['buttons'] ?? [])->map(fn ($b) => [
                'type' => 'reply',
                'reply' => ['id' => $prefix.$b['id'], 'title' => Str::limit(FlowContext::render($b['title'], $ctx), 20, '')],
            ])->values()->all()];
        } else {
            $action = [
                'button' => Str::limit($d['button'] ?? 'Ver opciones', 20, '') ?: 'Ver opciones',
                'sections' => [[
                    'title' => Str::limit($d['section'] ?? 'Opciones', 24, ''),
                    'rows' => collect($d['rows'] ?? [])->map(fn ($r) => array_filter([
                        'id' => $prefix.$r['id'],
                        'title' => Str::limit(FlowContext::render($r['title'], $ctx), 24, ''),
                        'description' => filled($r['description'] ?? null) ? Str::limit(FlowContext::render($r['description'], $ctx), 72, '') : null,
                    ]))->values()->all(),
                ]],
            ];
        }

        $interactive = array_filter([
            'type' => $kind,
            'body' => ['text' => Str::limit($text, 1024, '')],
            'footer' => filled($d['footer'] ?? null) ? ['text' => Str::limit($d['footer'], 60, '')] : null,
            'action' => $action,
        ]);

        $options = collect($kind === 'button' ? $d['buttons'] : $d['rows'])->pluck('title')->implode(' | ');
        $this->messenger->send($conversation, [
            'type' => 'interactive',
            'text' => $text."\n[".$options.']',
            'interactive' => $interactive,
        ], 'automation');

        $hours = max(1, min(720, (int) ($d['timeout_hours'] ?? 24)));

        return NodeResult::wait('reply', now()->addHours($hours), 'Esperando respuesta', 1);
    }

    private function aiReply(array $d, Conversation $conversation, array $ctx): NodeResult
    {
        if (($d['mode'] ?? 'generate') === 'agent') {
            // Le pasa la conversación al agente de IA completo (catálogo, pedidos, pagos).
            $conversation->update(['estado' => 'bot']);
            $lastIncoming = Message::where('conversation_id', $conversation->id)->where('direccion', 'incoming')->latest('id')->value('id');
            if ($lastIncoming) {
                ProcessAiResponseJob::dispatch($conversation->id, $lastIncoming);
            }

            return NodeResult::next('La IA toma la conversación');
        }

        if (! self::windowOpen($conversation)) {
            return NodeResult::fail('Ventana de 24 h cerrada: la IA no puede escribir un mensaje libre.');
        }

        $settings = AiSetting::current();
        $history = Message::where('conversation_id', $conversation->id)->latest('id')->take(12)->get()->reverse()
            ->map(fn ($m) => ($m->direccion === 'incoming' ? 'Cliente: ' : 'Nosotros: ').ConversationTranscript::describe($m))
            ->implode("\n");

        $business = $settings->business_name ?: config('app.name');
        $system = "Eres {$settings->bot_name}, {$settings->bot_role} de {$business}. Escribes un único mensaje de WhatsApp en español de Perú, "
            .'corto (1 a 3 líneas), natural y sin inventar precios ni promociones. Responde solo con el texto del mensaje.';
        $instruction = FlowContext::render($d['instruction'] ?? 'Escribe un mensaje breve y amable para continuar la conversación.', $ctx);

        try {
            $text = trim(app(AiEngine::class)->complete($settings, $system,
                "Cliente: {$ctx['contacto']['nombre']}\n\nÚltimos mensajes:\n{$history}\n\nInstrucción: {$instruction}", $conversation->id));
        } catch (\Throwable $e) {
            return NodeResult::fail('La IA no respondió: '.Str::limit($e->getMessage(), 200));
        }

        if ($text === '') {
            return NodeResult::fail('La IA devolvió un mensaje vacío.');
        }

        $this->messenger->text($conversation, $text, 'automation');

        return NodeResult::next(Str::limit($text, 120), 1);
    }

    private function wait(array $d): NodeResult
    {
        $amount = max(1, (int) ($d['amount'] ?? 1));
        $until = match ($d['unit'] ?? 'minutes') {
            'days' => now()->addDays(min($amount, 60)),
            'hours' => now()->addHours(min($amount, 24 * 60)),
            default => now()->addMinutes(min($amount, 60 * 24 * 60)),
        };

        return ($d['mode'] ?? 'duration') === 'reply'
            ? NodeResult::wait('reply', $until, 'Esperando respuesta hasta '.$until->timezone(config('flows.timezone'))->format('d/m H:i'))
            : NodeResult::wait('time', $until, 'Hasta '.$until->timezone(config('flows.timezone'))->format('d/m H:i'));
    }

    // ------------------------------------------------------------------
    // Acciones sobre la conversación
    // ------------------------------------------------------------------

    private function tag(string $type, array $d, Conversation $conversation): NodeResult
    {
        $tag = Tag::find($d['tag_id'] ?? null);
        if (! $tag) {
            return NodeResult::fail('La etiqueta ya no existe.');
        }

        $type === 'add_tag'
            ? $conversation->contact->tags()->syncWithoutDetaching([$tag->id])
            : $conversation->contact->tags()->detach($tag->id);

        $this->messenger->broadcastConversation($conversation);

        return NodeResult::next($tag->nombre);
    }

    private function assign(array $d, Conversation $conversation): NodeResult
    {
        if (($d['mode'] ?? 'user') === 'round_robin') {
            $roleIds = Role::whereIn('nombre', (array) ($d['roles'] ?? ['Asesor']))->pluck('id');
            $user = User::where('activo', true)->whereIn('rol_id', $roleIds)
                ->withCount(['conversations as open_count' => fn ($q) => $q->where('estado', '!=', 'cerrada')])
                ->orderBy('open_count')->orderBy('id')->first();
        } else {
            $user = User::where('activo', true)->find($d['user_id'] ?? null);
        }

        if (! $user) {
            return NodeResult::fail('No hay un asesor activo para asignar.');
        }

        $conversation->update(array_filter([
            'user_id' => $user->id,
            'estado' => ($d['take_over'] ?? true) ? 'humano' : null,
        ]));
        $this->messenger->broadcastConversation($conversation);

        return NodeResult::next($user->name);
    }

    private function setStatus(array $d, Conversation $conversation): NodeResult
    {
        $value = (string) ($d['value'] ?? '');

        if (($d['target'] ?? 'conversation') === 'order') {
            $order = Order::where('conversation_id', $conversation->id)->latest('id')->first();
            if (! $order || ! array_key_exists($value, config('flows.order_statuses'))) {
                return NodeResult::fail('La conversación no tiene pedidos.');
            }
            $order->update(['status' => $value]);

            return NodeResult::next("Pedido #{$order->id}: ".config("flows.order_statuses.{$value}"));
        }

        if (! array_key_exists($value, config('flows.conversation_statuses'))) {
            return NodeResult::fail('Estado no válido.');
        }

        $conversation->update(['estado' => $value, 'cerrada_at' => $value === 'cerrada' ? now() : $conversation->cerrada_at]);
        $this->messenger->broadcastConversation($conversation);

        return NodeResult::next(config("flows.conversation_statuses.{$value}"));
    }

    private function alert(array $d, FlowRun $run, Conversation $conversation, array $ctx): NodeResult
    {
        $title = FlowContext::render($d['title'] ?? '', $ctx);
        $this->alerts->send('flow_alert', $title, FlowContext::render($d['body'] ?? '', $ctx) ?: ($run->flow?->name ?? ''), [
            'url' => route('chat.show', $conversation->id, false),
            'severity' => in_array($d['severity'] ?? null, config('alerts.severities'), true) ? $d['severity'] : null,
            'data' => ['conversation_id' => $conversation->id, 'flow_id' => $run->flow_id],
        ]);

        return NodeResult::next($title);
    }

    private function paymentLink(array $d, Conversation $conversation, array $ctx): NodeResult
    {
        if (! CulqiSetting::current()->isReady()) {
            return new NodeResult('error', 'Los pagos en línea no están activos.');
        }

        $order = Order::where('conversation_id', $conversation->id)
            ->whereIn('status', PaymentService::PAYABLE_STATUSES)->latest('id')->first();
        if (! $order) {
            return new NodeResult('error', 'No hay un pedido pendiente de pago.');
        }

        $link = app(PaymentService::class)->linkFor($order);
        $template = filled($d['text'] ?? null) ? $d['text'] : AiSetting::current()->systemMessage('payment_link');
        $text = strtr(FlowContext::render($template, $ctx), [
            '{monto}' => number_format($link->amount, 2),
            '{horas}' => (string) max(1, (int) round(now()->diffInMinutes($link->expires_at) / 60)),
            '{link}' => $link->url(),
            '{pedido}' => (string) $order->id,
        ]);

        if (! self::windowOpen($conversation)) {
            return new NodeResult('error', 'Ventana de 24 h cerrada: no se puede enviar el link.');
        }

        $this->messenger->text($conversation, $text, 'automation');

        return new NodeResult('next', "Link del pedido #{$order->id}", sent: 1);
    }

    private function http(array $d, FlowRun $run, array $ctx): NodeResult
    {
        $url = FlowContext::render($d['url'] ?? '', $ctx);
        if ($reason = self::unsafeUrl($url)) {
            return new NodeResult('error', $reason);
        }

        $method = strtolower(in_array(strtoupper($d['method'] ?? 'GET'), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) ? $d['method'] : 'GET');
        $headers = collect($d['headers'] ?? [])->filter(fn ($h) => filled($h['key'] ?? null))
            ->mapWithKeys(fn ($h) => [trim($h['key']) => FlowContext::render($h['value'] ?? '', $ctx)])->all();
        $body = FlowContext::render($d['body'] ?? '', $ctx);

        try {
            $request = Http::withHeaders($headers)->timeout(10)->withOptions(['allow_redirects' => false])->acceptJson();
            $json = json_decode($body, true);
            $response = $method === 'get'
                ? $request->get($url)
                : (is_array($json) ? $request->{$method}($url, $json) : $request->withBody($body, 'text/plain')->{$method}($url));
        } catch (\Throwable $e) {
            $this->store($run, ['_http' => ['status' => 0]]);

            return new NodeResult('error', 'Sin respuesta: '.Str::limit($e->getMessage(), 150));
        }

        $vars = ['_http' => ['status' => $response->status()]];
        if (filled($d['save_as'] ?? null) && preg_match('/^[a-z_][a-z0-9_]{0,30}$/i', $d['save_as'])) {
            $vars[$d['save_as']] = $response->json() ?? Str::limit($response->body(), 2000);
        }
        $this->store($run, $vars);

        return new NodeResult($response->successful() ? 'next' : 'error', strtoupper($method)." {$response->status()}");
    }

    /** Evita llamadas a la red interna del servidor (SSRF). */
    public static function unsafeUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
            return 'La URL no es válida.';
        }

        $host = trim($parts['host'], '[]');
        if (in_array(strtolower($host), ['localhost'], true) || str_ends_with(strtolower($host), '.local') || str_ends_with(strtolower($host), '.internal')) {
            return 'No se permiten direcciones internas.';
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (! $ips) {
            return 'No se pudo resolver el dominio.';
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return 'No se permiten direcciones internas.';
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Lógica
    // ------------------------------------------------------------------

    private function condition(array $d, array $ctx): NodeResult
    {
        $rules = (array) ($d['rules'] ?? []);
        $results = array_map(fn ($r) => FlowContext::matches((array) $r, $ctx), $rules);
        $ok = ($d['match'] ?? 'all') === 'any' ? in_array(true, $results, true) : ! in_array(false, $results, true);

        return NodeResult::to($ok ? 'yes' : 'no', $ok ? 'Sí' : 'No');
    }

    private function switch(array $d, array $ctx): NodeResult
    {
        foreach ((array) ($d['cases'] ?? []) as $case) {
            $rule = ['field' => $d['field'] ?? '', 'var' => $d['var'] ?? null, 'operator' => $case['operator'] ?? 'contains', 'value' => $case['value'] ?? ''];
            if (FlowContext::matches($rule, $ctx)) {
                return NodeResult::to((string) $case['id'], (string) ($case['label'] ?? $case['value'] ?? ''));
            }
        }

        return NodeResult::to('default', 'Ninguna coincide');
    }

    private function setVariable(array $d, FlowRun $run, array $ctx): NodeResult
    {
        $value = FlowContext::render($d['value'] ?? '', $ctx);
        $this->store($run, [$d['name'] => $value]);

        return NodeResult::next("{$d['name']} = ".Str::limit($value, 60));
    }

    private function businessHours(array $d): NodeResult
    {
        $now = now(config('flows.timezone'));
        $day = collect($d['days'] ?? [])->firstWhere('day', $now->isoWeekday());
        $time = $now->format('H:i');

        $open = $day && ! empty($day['enabled'])
            && $time >= ($day['from'] ?? '00:00') && $time < ($day['to'] ?? '23:59');

        return NodeResult::to($open ? 'open' : 'closed', $open ? 'Abierto' : 'Cerrado');
    }

    private function store(FlowRun $run, array $vars): void
    {
        $run->variables = array_merge($run->variables ?? [], $vars);
    }
}
