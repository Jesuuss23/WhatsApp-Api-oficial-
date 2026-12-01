<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppGroup;
use App\Services\Flows\NodeExecutor;
use App\Services\WhatsApp\GroupsApi;
use App\Services\WhatsApp\OutboundMessageService;
use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\WhatsApp\WhatsAppConfig;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Pantalla «Grupos de WhatsApp» (Groups API, solo cuentas oficiales con insignia).
 * Crear y borrar los confirma Meta por webhook; el resto responde al momento.
 */
class WhatsAppGroupsController extends Controller
{
    public function index()
    {
        $chats = Conversation::whereIn('contact_id', WhatsAppGroup::whereNotNull('contact_id')->pluck('contact_id'))
            ->where('estado', '!=', 'cerrada')->pluck('id', 'contact_id');

        return Inertia::render('Settings/WhatsAppGroups', [
            'groups' => WhatsAppGroup::with('line:id,name')->where('status', '!=', 'deleted')->latest('id')->get()
                ->map(fn (WhatsAppGroup $g) => [
                    'id' => $g->id,
                    'group_id' => $g->group_id,
                    'subject' => $g->subject,
                    'description' => $g->description,
                    'approval_required' => $g->approval_required,
                    'invite_link' => $g->invite_link,
                    'status' => $g->status,
                    'status_label' => WhatsAppGroup::STATUSES[$g->status] ?? $g->status,
                    'participants' => array_values($g->participants ?? []),
                    'join_requests' => array_values($g->join_requests ?? []),
                    'line' => $g->line?->name,
                    'last_error' => $g->last_error,
                    'chat_id' => $g->contact_id ? ($chats[$g->contact_id] ?? null) : null,
                    'created_at' => $g->created_at?->diffForHumans(),
                ])->values(),
            'lines' => rescue(fn () => WhatsAppAccount::lines()->map(fn ($a) => ['id' => $a->id, 'name' => $a->name])->values(), [], false),
            'deletedCount' => WhatsAppGroup::where('status', 'deleted')->count(),
            'maxParticipants' => GroupsApi::MAX_PARTICIPANTS,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:2048'],
            'approval_required' => ['boolean'],
            'whatsapp_account_id' => ['nullable', Rule::exists('whatsapp_accounts', 'id')->where('is_active', true)],
        ], ['subject.required' => 'Ponle un nombre al grupo.']);

        $line = isset($data['whatsapp_account_id']) ? WhatsAppAccount::find($data['whatsapp_account_id']) : null;
        $api = $this->api($line);

        try {
            $result = $api->create($data['subject'], $data['description'] ?? null, (bool) ($data['approval_required'] ?? false));
        } catch (WhatsAppApiException $e) {
            return back()->with('error', 'Meta no creó el grupo: '.$e->getMessage());
        }

        $group = WhatsAppGroup::create([
            'whatsapp_account_id' => $line?->id ?? $api->config()->account?->id,
            'subject' => trim($data['subject']),
            'description' => $data['description'] ?? null,
            'approval_required' => (bool) ($data['approval_required'] ?? false),
            'request_id' => $result['request_id'] ?? null,
            'group_id' => $result['group_id'] ?? null,
            'status' => isset($result['group_id']) ? 'active' : 'creating',
            'created_by' => $request->user()->id,
        ]);
        if ($group->group_id) {
            $group->ensureContact();
        }
        Audit::log('groups.created', $group, ['subject' => $group->subject]);

        return back()->with('success', 'Grupo pedido a WhatsApp. En unos segundos aparece activo con su enlace de invitación.');
    }

    /** Trae de Meta los participantes, el enlace y las solicitudes (por si se perdió algún aviso). */
    public function sync(WhatsAppGroup $group)
    {
        $api = $this->api($group->line);

        try {
            if (! $group->group_id) {
                $found = collect($api->list())->where('subject', $group->subject)->sortByDesc('created_at')->first();
                if (! $found) {
                    return back()->with('error', 'WhatsApp todavía no confirma este grupo. Revisa que el webhook tenga suscrito el campo group_lifecycle_update.');
                }
                $group->forceFill(['group_id' => (string) $found['id'], 'status' => 'active'])->save();
            }

            $info = $api->info($group->group_id);
            $participants = collect($info['participants'] ?? [])->map(fn ($p) => [
                'wa_id' => (string) ($p['wa_id'] ?? $p['user_id'] ?? ''),
                'name' => $p['username'] ?? $group->participantName($p['wa_id'] ?? null),
            ])->filter(fn ($p) => $p['wa_id'] !== '')->values()->all();

            $group->participants = [];
            $group->addParticipants($participants);
            $group->fill([
                'subject' => isset($info['subject']) ? mb_substr((string) $info['subject'], 0, 128) : $group->subject,
                'description' => $info['description'] ?? $group->description,
                'approval_required' => isset($info['join_approval_mode']) ? $info['join_approval_mode'] === 'approval_required' : $group->approval_required,
                'status' => ! empty($info['suspended']) ? 'suspended' : 'active',
                'invite_link' => $api->inviteLink($group->group_id) ?? $group->invite_link,
                'join_requests' => $group->approval_required || ($info['join_approval_mode'] ?? null) === 'approval_required'
                    ? collect($api->joinRequests($group->group_id))->map(fn ($r) => [
                        'id' => (string) ($r['join_request_id'] ?? ''),
                        'wa_id' => (string) ($r['wa_id'] ?? ''),
                        'at' => isset($r['creation_timestamp']) ? date('Y-m-d H:i:s', (int) $r['creation_timestamp']) : null,
                    ])->filter(fn ($r) => $r['id'] !== '')->values()->all()
                    : [],
                'last_error' => null,
                'synced_at' => now(),
            ])->save();
            $group->ensureContact();
        } catch (WhatsAppApiException $e) {
            $group->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return back()->with('error', 'No se pudo actualizar: '.$e->getMessage());
        }

        return back()->with('success', "«{$group->subject}» actualizado.");
    }

    public function update(Request $request, WhatsAppGroup $group)
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:2048'],
        ]);

        return $this->call($group, function (GroupsApi $api) use ($group, $data) {
            $api->updateSettings($group->group_id, $data['subject'], $data['description'] ?? '');
            $group->update(['subject' => trim($data['subject']), 'description' => $data['description'] ?? null]);
            $group->contact?->update(['nombre_whatsapp' => $group->subject]);
            Audit::log('groups.updated', $group, ['subject' => $group->subject]);

            return 'Grupo actualizado.';
        });
    }

    public function resetLink(WhatsAppGroup $group)
    {
        return $this->call($group, function (GroupsApi $api) use ($group) {
            $group->update(['invite_link' => $api->inviteLink($group->group_id, true)]);
            Audit::log('groups.link_reset', $group);

            return 'Enlace nuevo listo. El anterior ya no sirve.';
        });
    }

    public function removeParticipant(Request $request, WhatsAppGroup $group)
    {
        $waId = (string) $request->validate(['wa_id' => ['required', 'string', 'max:32']])['wa_id'];

        return $this->call($group, function (GroupsApi $api) use ($group, $waId) {
            $api->removeParticipants($group->group_id, [$waId]);
            $group->removeParticipants([$waId]);
            $group->save();
            Audit::log('groups.participant_removed', $group, ['wa_id' => $waId]);

            return "+{$waId} salió del grupo.";
        });
    }

    public function answerRequest(Request $request, WhatsAppGroup $group)
    {
        $data = $request->validate(['id' => ['required', 'string', 'max:128'], 'approve' => ['required', 'boolean']]);

        return $this->call($group, function (GroupsApi $api) use ($group, $data) {
            if ($data['approve'] && count($group->participants ?? []) >= GroupsApi::MAX_PARTICIPANTS) {
                throw new WhatsAppApiException('El grupo ya tiene '.GroupsApi::MAX_PARTICIPANTS.' personas, que es el máximo.', 'full');
            }
            $api->answerJoinRequests($group->group_id, [$data['id']], (bool) $data['approve']);
            $group->update(['join_requests' => collect($group->join_requests ?? [])->reject(fn ($r) => ($r['id'] ?? null) === $data['id'])->values()->all()]);

            return $data['approve'] ? 'Solicitud aprobada.' : 'Solicitud rechazada.';
        });
    }

    public function destroy(WhatsAppGroup $group)
    {
        if (! $group->group_id) {
            $group->update(['status' => 'deleted']);

            return back()->with('success', 'Grupo quitado de la lista.');
        }

        return $this->call($group, function (GroupsApi $api) use ($group) {
            $api->deleteGroup($group->group_id);
            $group->update(['status' => 'deleted', 'invite_link' => null, 'join_requests' => []]);
            $group->contact?->conversations()->where('estado', '!=', 'cerrada')->update(['estado' => 'cerrada']);
            Audit::log('groups.deleted', $group, ['subject' => $group->subject]);

            return 'Grupo eliminado en WhatsApp. Su historial queda en la bandeja.';
        }, allowSuspended: true);
    }

    /** Abre el chat del grupo en la bandeja (lo crea si no hay uno abierto). */
    public function chat(WhatsAppGroup $group)
    {
        abort_unless($group->isLive(), 404);
        $contact = $group->ensureContact();
        $conversation = Conversation::where('contact_id', $contact->id)->where('estado', '!=', 'cerrada')->first()
            ?? Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano', 'whatsapp_account_id' => $group->whatsapp_account_id]);

        return redirect()->route('chat.show', $conversation->id);
    }

    /** Manda el enlace de invitación al chat de un cliente (dentro de su ventana de 24 h). */
    public function sendInvite(Request $request, WhatsAppGroup $group, OutboundMessageService $outbound)
    {
        $contact = Contact::findOrFail($request->validate(['contact_id' => ['required', 'integer']])['contact_id']);
        if (! $group->isLive() || ! $group->invite_link) {
            return back()->with('error', 'El grupo aún no tiene enlace de invitación. Pulsa «Actualizar».');
        }
        if (! $contact->isWhatsApp() || ! $contact->phone()) {
            return back()->with('error', 'Solo se puede invitar a clientes de WhatsApp.');
        }
        if (collect($group->participants ?? [])->contains('wa_id', $contact->whatsapp_id)) {
            return back()->with('error', 'Ese cliente ya está en el grupo.');
        }
        $conversation = Conversation::where('contact_id', $contact->id)->where('estado', '!=', 'cerrada')->latest('id')->first();
        if (! $conversation || ! NodeExecutor::windowOpen($conversation)) {
            return back()->with('error', 'Pasaron más de 24 h desde el último mensaje de ese cliente: WhatsApp solo deja enviarle una plantilla. Copia el enlace y úsalo en una plantilla aprobada.');
        }

        $outbound->queue($conversation, [
            'type' => 'text',
            'text' => "Te invitamos al grupo «{$group->subject}» de WhatsApp. Entra aquí: {$group->invite_link}",
            'preview_url' => true,
        ], $request->user());

        return back()->with('success', 'Invitación enviada a '.($contact->nombre_whatsapp ?: '+'.$contact->whatsapp_id).'.');
    }

    private function api(?WhatsAppAccount $line): GroupsApi
    {
        return new GroupsApi($line ? WhatsAppConfig::forAccount($line) : WhatsAppConfig::resolve());
    }

    private function call(WhatsAppGroup $group, callable $fn, bool $allowSuspended = false)
    {
        if (! $group->group_id || ! in_array($group->status, $allowSuspended ? ['active', 'suspended'] : ['active'], true)) {
            return back()->with('error', $group->status === 'suspended' ? 'WhatsApp suspendió este grupo.' : 'El grupo aún no está activo en WhatsApp.');
        }

        try {
            $message = $fn($this->api($group->line));
        } catch (WhatsAppApiException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $message);
    }
}
