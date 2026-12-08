<?php

namespace App\Services\Messaging;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Services\Ai\BotMessenger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Campañas: siempre con plantilla aprobada, a un segmento de clientes,
 * enviadas de a pocos por minuto y nunca a quien pidió la baja.
 */
class CampaignService
{
    /** Días que se atribuye una compra a la campaña. */
    public const ATTRIBUTION_DAYS = 7;

    public function __construct(private BotMessenger $messenger) {}

    public static function defaultFilters(): array
    {
        return ['tags_any' => [], 'tags_none' => [], 'purchase' => 'any', 'purchase_days' => 30, 'active_days' => null];
    }

    /**
     * Clientes que entran en el segmento (sin bajas ni anonimizados). Las campañas
     * van solo por la línea oficial: no entran los clientes que solo hablaron con
     * un número personal (Evolution) ni los que WhatsApp solo identifica por «@lid».
     */
    public function audience(array $filters): Builder
    {
        $f = array_replace(self::defaultFilters(), $filters);
        $days = max(1, (int) $f['purchase_days']);
        $valid = fn ($q) => $q->whereNotIn('status', ['cancelado', 'rechazado']);

        return Contact::query()
            ->whereNull('marketing_opt_out_at')
            ->whereNotNull('whatsapp_id')->where('whatsapp_id', 'not like', 'anon-%')->where('whatsapp_id', 'not like', '%@%')->where('channel', 'whatsapp')
            ->where(fn ($q) => $q->whereHas('conversations', fn ($c) => $c->whereNull('personal_account_id'))
                ->orWhereDoesntHave('conversations', fn ($c) => $c->whereNotNull('personal_account_id')))
            ->when($f['tags_any'], fn ($q, $ids) => $q->whereHas('tags', fn ($t) => $t->whereIn('tags.id', $ids)))
            ->when($f['tags_none'], fn ($q, $ids) => $q->whereDoesntHave('tags', fn ($t) => $t->whereIn('tags.id', $ids)))
            ->when($f['purchase'] === 'never', fn ($q) => $q->whereDoesntHave('orders', $valid))
            ->when($f['purchase'] === 'recent', fn ($q) => $q->whereHas('orders', fn ($o) => $valid($o)->where('created_at', '>=', now()->subDays($days))))
            ->when($f['purchase'] === 'lapsed', fn ($q) => $q
                ->whereHas('orders', $valid)
                ->whereDoesntHave('orders', fn ($o) => $valid($o)->where('created_at', '>=', now()->subDays($days))))
            ->when($f['active_days'], fn ($q, $d) => $q->whereHas('messages', fn ($m) => $m
                ->where('direccion', 'incoming')->whereNull('personal_account_id')->where('created_at', '>=', now()->subDays((int) $d))));
    }

    /** Arma la lista de destinatarios con el segmento de este momento. */
    public function materialize(Campaign $campaign): int
    {
        $now = now();

        $this->audience($campaign->filters ?? [])->select('contacts.id')->orderBy('contacts.id')
            ->chunk(500, function ($contacts) use ($campaign, $now) {
                CampaignRecipient::insertOrIgnore($contacts->map(fn ($c) => [
                    'campaign_id' => $campaign->id,
                    'contact_id' => $c->id,
                    'status' => 'pending',
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });

        $count = $campaign->recipients()->count();
        $campaign->update(['recipients_count' => $count]);

        return $count;
    }

    public function start(Campaign $campaign): void
    {
        DB::transaction(function () use ($campaign) {
            $campaign->update(['status' => 'sending', 'started_at' => $campaign->started_at ?? now()]);
            $this->materialize($campaign);
        });
    }

    /** Se llama cada minuto: arranca las programadas y envía el siguiente grupo. */
    public function tick(): int
    {
        Campaign::where('status', 'scheduled')->where('scheduled_at', '<=', now())->get()
            ->each(fn (Campaign $c) => $this->start($c));

        $sent = 0;
        foreach (Campaign::where('status', 'sending')->get() as $campaign) {
            $sent += $this->sendBatch($campaign);
        }

        return $sent;
    }

    public function sendBatch(Campaign $campaign): int
    {
        $template = $campaign->template();
        if ($template && ($problem = TemplateCatalog::problem($template, $campaign->params ?? [], $campaign->header_url))) {
            $campaign->update(['status' => 'paused']);
            app(\App\Services\Alerts\AlertService::class)->send('message_failed', "Campaña «{$campaign->name}» pausada", $problem, [
                'url' => route('campaigns.show', $campaign, false),
                'throttle_key' => 'campaign-'.$campaign->id,
            ]);

            return 0;
        }

        $batch = $campaign->recipients()->where('status', 'pending')->with('contact')
            ->orderBy('id')->limit(max(1, $campaign->per_minute))->get();

        $sent = 0;
        foreach ($batch as $recipient) {
            $sent += $this->sendTo($campaign, $recipient, $template) ? 1 : 0;
        }

        if (! $campaign->recipients()->where('status', 'pending')->exists()) {
            $campaign->update(['status' => 'completed', 'finished_at' => now()]);
        }

        return $sent;
    }

    private function sendTo(Campaign $campaign, CampaignRecipient $recipient, $template): bool
    {
        $contact = $recipient->contact;

        // Se vuelve a revisar al enviar: pudo pedir la baja después de armar la lista.
        $skip = match (true) {
            ! $contact || ! CustomerNotifier::reachable($contact) => 'Sin número válido',
            (bool) $contact->marketing_opt_out_at => 'Pidió no recibir promociones',
            default => null,
        };
        if ($skip) {
            $recipient->update(['status' => 'skipped', 'skip_reason' => $skip]);

            return false;
        }

        $conversation = Conversation::openFor($contact->id)
            ?? Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);

        $built = TemplateCatalog::build($template, $campaign->template_name, $campaign->template_language,
            $campaign->params ?? [], $campaign->header_url, MessageVars::forContact($contact));

        $message = $this->messenger->send($conversation, ['type' => 'template'] + $built, 'campaign');
        $recipient->update(['status' => 'queued', 'message_id' => $message->id, 'sent_at' => now()]);

        return true;
    }

    /** Un pedido nuevo de alguien que recibió una campaña hace poco: se le atribuye. */
    public static function attributeOrder(Order $order): void
    {
        if (! $order->contact_id) {
            return;
        }

        CampaignRecipient::where('contact_id', $order->contact_id)->whereNull('order_id')
            ->whereNotNull('sent_at')->where('sent_at', '>=', now()->subDays(self::ATTRIBUTION_DAYS))
            ->latest('sent_at')->first()?->update(['order_id' => $order->id]);
    }

    /** Resultados de una campaña. */
    public function stats(Campaign $campaign): array
    {
        $base = CampaignRecipient::where('campaign_recipients.campaign_id', $campaign->id);
        $statuses = (clone $base)->join('messages', 'messages.id', '=', 'campaign_recipients.message_id')
            ->selectRaw('messages.estado, COUNT(*) as n')->groupBy('messages.estado')->pluck('n', 'estado');

        $sent = (int) $statuses->except(['pending', 'failed'])->sum();
        $delivered = (int) ($statuses['delivered'] ?? 0) + (int) ($statuses['read'] ?? 0);
        $orders = (clone $base)->whereNotNull('campaign_recipients.order_id')
            ->join('orders', 'orders.id', '=', 'campaign_recipients.order_id')
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(orders.total), 0) as total')->first();

        return [
            'total' => $campaign->recipients_count,
            'pending' => (clone $base)->where('status', 'pending')->count(),
            'queued' => (int) ($statuses['pending'] ?? 0),
            'sent' => $sent,
            'delivered' => $delivered,
            'read' => (int) ($statuses['read'] ?? 0),
            'failed' => (int) ($statuses['failed'] ?? 0),
            'skipped' => (clone $base)->where('status', 'skipped')->count(),
            'replied' => (clone $base)->whereNotNull('replied_at')->count(),
            'unsubscribed' => (clone $base)->whereNotNull('unsubscribed_at')->count(),
            'orders' => (int) ($orders->n ?? 0),
            'revenue' => round((float) ($orders->total ?? 0), 2),
        ];
    }
}
