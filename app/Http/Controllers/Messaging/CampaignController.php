<?php

namespace App\Http\Controllers\Messaging;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Tag;
use App\Models\WhatsAppTemplate;
use App\Services\Messaging\CampaignService;
use App\Services\Messaging\MessageVars;
use App\Services\Messaging\TemplateCatalog;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class CampaignController extends Controller
{
    public function __construct(private CampaignService $service) {}

    public function index()
    {
        $campaigns = Campaign::latest('id')->paginate(15)->through(fn (Campaign $c) => $this->present($c) + [
            'stats' => $this->service->stats($c),
        ]);

        return Inertia::render('Campaigns/Index', [
            'campaigns' => $campaigns,
            'statuses' => Campaign::STATUSES,
        ]);
    }

    public function create(TemplateCatalog $catalog)
    {
        return $this->form(new Campaign([
            'per_minute' => 20,
            'filters' => CampaignService::defaultFilters(),
            'params' => [],
        ]), $catalog);
    }

    public function edit(Campaign $campaign, TemplateCatalog $catalog)
    {
        abort_unless($campaign->isEditable(), 403, 'La campaña ya se envió.');

        return $this->form($campaign, $catalog);
    }

    private function form(Campaign $campaign, TemplateCatalog $catalog)
    {
        return Inertia::render('Campaigns/Form', [
            'campaign' => $campaign->exists ? $this->present($campaign) : null,
            'initial' => [
                'name' => $campaign->name ?? '',
                'template_name' => $campaign->template_name,
                'template_language' => $campaign->template_language,
                'params' => $campaign->params ?? [],
                'header_url' => $campaign->header_url,
                'filters' => array_replace(CampaignService::defaultFilters(), $campaign->filters ?? []),
                'per_minute' => $campaign->per_minute ?? 20,
                'scheduled_at' => $campaign->scheduled_at?->timezone('America/Lima')->format('Y-m-d\TH:i'),
            ],
            'templates' => $catalog->options(),
            'tags' => Tag::orderBy('nombre')->get(['id', 'nombre', 'color_hex']),
            'vars' => MessageVars::CONTACT,
        ]);
    }

    public function store(Request $request)
    {
        $campaign = Campaign::create($this->validated($request) + ['status' => 'draft', 'created_by' => $request->user()->id]);
        Audit::log('campaign.created', $campaign);

        return redirect()->route('campaigns.show', $campaign)->with('success', 'Campaña guardada como borrador.');
    }

    public function update(Request $request, Campaign $campaign)
    {
        abort_unless($campaign->isEditable(), 403, 'La campaña ya se envió.');
        $campaign->update($this->validated($request) + ['status' => 'draft', 'scheduled_at' => null]);

        return redirect()->route('campaigns.show', $campaign)->with('success', 'Campaña actualizada. Vuelve a programarla o envíala.');
    }

    public function destroy(Campaign $campaign)
    {
        abort_unless($campaign->status === 'draft', 403, 'Solo se borran borradores. Una campaña enviada se puede cancelar.');
        $campaign->delete();

        return redirect()->route('campaigns.index')->with('success', 'Borrador eliminado.');
    }

    /** Cuántos clientes entran y cómo queda el mensaje para uno de ellos. */
    public function preview(Request $request)
    {
        $data = $request->validate([
            'filters' => 'nullable|array',
            'template_name' => 'nullable|string|max:255',
            'template_language' => 'nullable|string|max:20',
            'params' => 'nullable|array|max:10',
            'header_url' => 'nullable|string|max:1000',
        ]);
        $filters = $this->filters($data['filters'] ?? []);
        $query = $this->service->audience($filters);
        $count = (clone $query)->count();
        $sample = (clone $query)->latest('updated_at')->limit(8)->get();

        $message = null;
        if (filled($data['template_name'] ?? null) && $sample->isNotEmpty()) {
            $template = WhatsAppTemplate::findByKey($data['template_name'], $data['template_language'] ?? 'es');
            $message = TemplateCatalog::build($template, $data['template_name'], $data['template_language'] ?? 'es',
                $data['params'] ?? [], $data['header_url'] ?? null, MessageVars::forContact($sample->first()))['text'];
        }

        return response()->json([
            'count' => $count,
            'sample' => $sample->map(fn ($c) => $c->nombre_personalizado ?: $c->nombre_whatsapp ?: '+'.$c->whatsapp_id)->values(),
            'message' => $message,
        ]);
    }

    public function launch(Request $request, Campaign $campaign)
    {
        abort_unless($campaign->isEditable(), 403, 'La campaña ya se envió.');
        $data = $request->validate([
            'mode' => 'required|in:now,schedule',
            'scheduled_at' => 'required_if:mode,schedule|nullable|date|after:now',
        ], [], ['scheduled_at' => 'fecha de envío']);

        $this->assertSendable($campaign);

        if ($data['mode'] === 'schedule') {
            $at = \Illuminate\Support\Carbon::parse($data['scheduled_at'], 'America/Lima');
            $campaign->update(['status' => 'scheduled', 'scheduled_at' => $at]);
            Audit::log('campaign.scheduled', $campaign);

            return back()->with('success', 'Campaña programada para el '.$at->format('d/m/Y H:i').'.');
        }

        $this->service->start($campaign);
        if ($campaign->recipients_count === 0) {
            $campaign->update(['status' => 'completed', 'finished_at' => now()]);

            return back()->with('error', 'Ningún cliente entra en el segmento. La campaña se cerró sin enviar.');
        }
        $this->service->sendBatch($campaign->fresh());
        Audit::log('campaign.started', $campaign, ['recipients' => $campaign->recipients_count]);

        return back()->with('success', "Enviando a {$campaign->recipients_count} clientes, {$campaign->per_minute} por minuto.");
    }

    public function pause(Campaign $campaign)
    {
        abort_unless($campaign->status === 'sending', 422);
        $campaign->update(['status' => 'paused']);

        return back()->with('success', 'Campaña pausada.');
    }

    public function resume(Campaign $campaign)
    {
        abort_unless($campaign->status === 'paused', 422);
        $this->assertSendable($campaign);
        $campaign->update(['status' => 'sending']);

        return back()->with('success', 'Campaña reanudada.');
    }

    public function cancel(Campaign $campaign)
    {
        abort_unless(in_array($campaign->status, ['scheduled', 'sending', 'paused'], true), 422);
        $campaign->recipients()->where('status', 'pending')->update(['status' => 'skipped', 'skip_reason' => 'Campaña cancelada']);
        $campaign->update(['status' => 'cancelled', 'finished_at' => now()]);
        Audit::log('campaign.cancelled', $campaign);

        return back()->with('success', 'Campaña cancelada. Los mensajes que ya salieron no se pueden retirar.');
    }

    public function show(Request $request, Campaign $campaign)
    {
        $filter = $request->query('filtro');
        $recipients = $campaign->recipients()->with(['contact:id,nombre_whatsapp,nombre_personalizado,whatsapp_id', 'message:id,estado,error_message,conversation_id', 'order:id,total'])
            ->when($filter === 'leyeron', fn ($q) => $q->whereHas('message', fn ($m) => $m->where('estado', 'read')))
            ->when($filter === 'respondieron', fn ($q) => $q->whereNotNull('replied_at'))
            ->when($filter === 'compraron', fn ($q) => $q->whereNotNull('order_id'))
            ->when($filter === 'fallaron', fn ($q) => $q->where(fn ($w) => $w->where('status', 'skipped')->orWhereHas('message', fn ($m) => $m->where('estado', 'failed'))))
            ->orderBy('id')->paginate(25)->withQueryString()
            ->through(fn ($r) => [
                'id' => $r->id,
                'name' => $r->contact ? ($r->contact->nombre_personalizado ?: $r->contact->nombre_whatsapp ?: '+'.$r->contact->whatsapp_id) : '—',
                'status' => $r->status,
                'skip_reason' => $r->skip_reason,
                'message_status' => $r->message?->estado,
                'error' => $r->message?->error_message,
                'conversation_id' => $r->message?->conversation_id,
                'sent_at' => $r->sent_at?->timezone('America/Lima')->format('d/m H:i'),
                'replied' => (bool) $r->replied_at,
                'unsubscribed' => (bool) $r->unsubscribed_at,
                'order' => $r->order ? ['id' => $r->order->id, 'total' => (float) $r->order->total] : null,
            ]);

        $template = $campaign->template();

        return Inertia::render('Campaigns/Show', [
            'campaign' => $this->present($campaign) + [
                'filters' => $campaign->filters,
                'params' => $campaign->params,
                'header_url' => $campaign->header_url,
                'creator' => $campaign->creator?->name,
            ],
            'template' => $template?->toOption(),
            'preview' => TemplateCatalog::build($template, $campaign->template_name, $campaign->template_language, $campaign->params ?? [], $campaign->header_url, [
                'nombre' => 'Rosa', 'cliente' => 'Rosa', 'ultima_compra' => now()->subDays(40)->format('d/m/Y'), 'negocio' => config('app.name'),
            ])['text'],
            'stats' => $this->service->stats($campaign),
            'recipients' => $recipients,
            'filter' => $filter,
            'tags' => Tag::whereIn('id', array_merge($campaign->filters['tags_any'] ?? [], $campaign->filters['tags_none'] ?? []))->pluck('nombre', 'id'),
            'problem' => $campaign->isEditable() || $campaign->status === 'paused'
                ? ($template || WhatsAppTemplate::exists() ? TemplateCatalog::problem($template, $campaign->params ?? [], $campaign->header_url) : null)
                : null,
        ]);
    }

    private function present(Campaign $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'status' => $c->status,
            'template_name' => $c->template_name,
            'template_language' => $c->template_language,
            'per_minute' => $c->per_minute,
            'recipients_count' => $c->recipients_count,
            'scheduled_at' => $c->scheduled_at?->timezone('America/Lima')->format('d/m/Y H:i'),
            'started_at' => $c->started_at?->timezone('America/Lima')->format('d/m/Y H:i'),
            'finished_at' => $c->finished_at?->timezone('America/Lima')->format('d/m/Y H:i'),
            'created_at' => $c->created_at?->timezone('America/Lima')->format('d/m/Y'),
            'editable' => $c->isEditable(),
        ];
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'template_name' => 'required|string|max:255',
            'template_language' => 'required|string|max:20',
            'params' => 'nullable|array|max:10',
            'params.*' => 'nullable|string|max:300',
            'header_url' => 'nullable|url:https|max:1000',
            'filters' => 'nullable|array',
            'per_minute' => 'required|integer|min:1|max:200',
        ], [], ['template_name' => 'plantilla', 'per_minute' => 'mensajes por minuto', 'header_url' => 'enlace de la cabecera']);

        $data['params'] = array_values(array_map(fn ($p) => (string) $p, $data['params'] ?? []));
        $data['filters'] = $this->filters($data['filters'] ?? []);

        $template = WhatsAppTemplate::findByKey($data['template_name'], $data['template_language']);
        if ($problem = TemplateCatalog::problem($template, $data['params'], $data['header_url'] ?? null)) {
            throw ValidationException::withMessages(['template_name' => $problem]);
        }

        return $data;
    }

    private function filters(array $input): array
    {
        $f = validator($input, [
            'tags_any' => 'nullable|array', 'tags_any.*' => 'integer',
            'tags_none' => 'nullable|array', 'tags_none.*' => 'integer',
            'purchase' => ['nullable', Rule::in(['any', 'never', 'recent', 'lapsed'])],
            'purchase_days' => 'nullable|integer|min:1|max:730',
            'active_days' => 'nullable|integer|min:1|max:730',
        ])->validate();

        return [
            'tags_any' => array_map('intval', $f['tags_any'] ?? []),
            'tags_none' => array_map('intval', $f['tags_none'] ?? []),
            'purchase' => $f['purchase'] ?? 'any',
            'purchase_days' => (int) ($f['purchase_days'] ?? 30),
            'active_days' => isset($f['active_days']) ? (int) $f['active_days'] : null,
        ];
    }

    private function assertSendable(Campaign $campaign): void
    {
        $problem = TemplateCatalog::problem($campaign->template(), $campaign->params ?? [], $campaign->header_url);
        if ($problem) {
            throw ValidationException::withMessages(['template_name' => $problem]);
        }
    }
}
