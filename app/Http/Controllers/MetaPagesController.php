<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MetaPage;
use App\Services\Meta\MessengerService;
use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\WhatsApp\WhatsAppConfig;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Pantalla «Facebook e Instagram» (Plan 14, parte 3): páginas conectadas para
 * atender Messenger y los mensajes directos de Instagram en la misma bandeja.
 */
class MetaPagesController extends Controller
{
    public function edit()
    {
        return Inertia::render('Settings/MetaPages', [
            'pages' => MetaPage::orderBy('id')->get()->map(fn (MetaPage $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'page_id' => $p->page_id,
                'instagram_account_id' => $p->instagram_account_id,
                'instagram_username' => $p->instagram_username,
                'messenger_enabled' => $p->messenger_enabled,
                'instagram_enabled' => $p->instagram_enabled,
                'is_active' => $p->is_active,
                'access_token_masked' => \App\Models\WhatsAppAccount::mask($p->access_token),
                'last_verified_at' => $p->last_verified_at?->diffForHumans(),
                'last_error' => $p->last_error,
                'last_webhook_at' => $p->last_webhook_at?->diffForHumans(),
                'open_chats' => Conversation::where('meta_page_id', $p->id)->where('estado', '!=', 'cerrada')->count(),
            ])->values(),
            'webhookUrl' => route('webhooks.meta'),
            'verifyToken' => WhatsAppConfig::resolve()->verifyToken,
            'hasAppSecret' => WhatsAppConfig::appSecrets() !== [],
            'contacts' => [
                'messenger' => Contact::where('channel', 'messenger')->count(),
                'instagram' => Contact::where('channel', 'instagram')->count(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $page = MetaPage::create($data + ['is_active' => true]);
        Audit::log('meta.page_connected', $page, ['name' => $page->name, 'page_id' => $page->page_id]);

        return $this->test($page, 'Página guardada.');
    }

    public function update(Request $request, MetaPage $page)
    {
        $page->fill($this->validated($request, $page));
        if ($page->isDirty(['page_id', 'access_token'])) {
            $page->last_verified_at = null;
        }
        $page->save();
        Audit::log('meta.page_updated', $page, collect($page->getChanges())->except(['access_token', 'updated_at'])->all());

        return back()->with('success', "«{$page->name}» guardada.");
    }

    /** Comprueba el token y trae el Instagram vinculado a la página. */
    public function test(MetaPage $page, string $prefix = '')
    {
        try {
            $info = (new MessengerService($page))->pageInfo();
        } catch (WhatsAppApiException $e) {
            $page->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return back()->with('error', trim("{$prefix} No conecta: ".$e->getMessage()));
        }

        $ig = $info['instagram_business_account'] ?? null;
        $page->update([
            'name' => $info['name'] ?? $page->name,
            'instagram_account_id' => $ig['id'] ?? $page->instagram_account_id,
            'instagram_username' => $ig['username'] ?? $page->instagram_username,
            'last_verified_at' => now(),
            'last_error' => null,
        ]);

        return back()->with('success', trim("{$prefix} Conectada con {$page->name}".($page->instagram_username ? " e Instagram @{$page->instagram_username}" : ' (sin Instagram vinculado)').'.'));
    }

    public function destroy(MetaPage $page)
    {
        Audit::log('meta.page_removed', $page, ['name' => $page->name]);
        $page->delete();

        return back()->with('success', 'Página desconectada. Sus chats quedan en la bandeja, pero ya no se pueden responder.');
    }

    private function validated(Request $request, ?MetaPage $page = null): array
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:100'],
            'page_id' => ['required', 'string', 'regex:/^\d{5,30}$/', Rule::unique('meta_pages', 'page_id')->ignore($page?->id)],
            'access_token' => [$page ? 'nullable' : 'required', 'string', 'min:20', 'max:1000'],
            'messenger_enabled' => ['boolean'],
            'instagram_enabled' => ['boolean'],
            'is_active' => ['boolean'],
        ], [
            'page_id.regex' => 'El ID de la página son solo números (Página → Información → ID de la página).',
            'page_id.unique' => 'Esa página ya está conectada.',
        ]);
        if (blank($data['access_token'] ?? null)) {
            unset($data['access_token']);
        }
        $data['name'] = ($data['name'] ?? null) ?: ($page?->name ?? 'Página de Facebook');

        return $data;
    }
}
