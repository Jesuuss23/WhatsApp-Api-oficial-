<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppAccount;
use App\Models\WhatsAppGroup;
use App\Services\Alerts\AlertService;
use Illuminate\Support\Facades\Log;

/**
 * Avisos de Meta sobre los grupos (campos group_lifecycle_update,
 * group_participants_update, group_settings_update y group_status_update).
 * Llegan en entry[].changes[].value.groups[].
 */
class GroupEvents
{
    public function __construct(protected AlertService $alerts) {}

    /** @param  list<array<string, mixed>>  $events */
    public function apply(array $events, ?WhatsAppAccount $line): void
    {
        foreach ($events as $event) {
            try {
                $this->one($event, $line);
            } catch (\Throwable $e) {
                Log::warning('Aviso de grupo no procesado: '.$e->getMessage(), ['event' => $event]);
            }
        }
    }

    protected function one(array $event, ?WhatsAppAccount $line): void
    {
        $type = (string) ($event['type'] ?? '');
        $groupId = isset($event['group_id']) ? (string) $event['group_id'] : null;

        if ($type === 'group_create') {
            $this->created($event, $groupId, $line);

            return;
        }

        $group = $groupId ? WhatsAppGroup::where('group_id', $groupId)->first() : null;
        if (! $group) {
            return; // grupo que no se creó desde el panel
        }

        match ($type) {
            'group_delete' => $this->deleted($group, $event),
            'group_participants_add' => $this->joined($group, $event),
            'group_participants_remove' => $this->left($group, $event),
            'group_join_request_created' => $this->joinRequest($group, $event),
            'group_join_request_revoked' => $this->joinRequestRevoked($group, $event),
            'group_settings_update' => $this->settings($group, $event),
            'group_suspend' => $this->suspended($group, true),
            'group_suspend_cleared' => $this->suspended($group, false),
            default => null,
        };
    }

    protected function created(array $event, ?string $groupId, ?WhatsAppAccount $line): void
    {
        $requestId = $event['request_id'] ?? null;
        $group = ($groupId ? WhatsAppGroup::where('group_id', $groupId)->first() : null)
            ?? ($requestId ? WhatsAppGroup::where('request_id', $requestId)->first() : null)
            // Meta no siempre devuelve el request_id al crear: se usa el último pendiente con el mismo nombre en esa línea.
            ?? WhatsAppGroup::where('status', 'creating')
                ->where('subject', mb_substr((string) ($event['subject'] ?? ''), 0, 128))
                ->when($line, fn ($q) => $q->where(fn ($q) => $q->where('whatsapp_account_id', $line->id)->orWhereNull('whatsapp_account_id')))
                ->latest('id')->first();

        if (! empty($event['errors'])) {
            $reason = WhatsAppApiException::humanize(
                isset($event['errors'][0]['code']) ? (string) $event['errors'][0]['code'] : null,
                $event['errors'][0]['error_data']['details'] ?? $event['errors'][0]['message'] ?? $event['errors'][0]['title'] ?? null,
            );
            $group?->update(['status' => 'failed', 'last_error' => mb_substr($reason, 0, 500)]);
            $this->alerts->send('group_event', 'Meta no creó un grupo', ($group?->subject ?? 'Grupo').': '.$reason, [
                'url' => route('groups.index', [], false),
            ]);

            return;
        }

        if (! $groupId) {
            return;
        }

        $group ??= WhatsAppGroup::create([
            'whatsapp_account_id' => $line?->id,
            'subject' => mb_substr((string) ($event['subject'] ?? 'Grupo'), 0, 128),
        ]);

        $group->fill(array_filter([
            'group_id' => $groupId,
            'request_id' => $requestId ?? $group->request_id,
            'subject' => isset($event['subject']) ? mb_substr((string) $event['subject'], 0, 128) : null,
            'invite_link' => $event['invite_link'] ?? null,
            'approval_required' => isset($event['join_approval_mode']) ? $event['join_approval_mode'] === 'approval_required' : null,
        ], fn ($v) => $v !== null));
        $group->status = 'active';
        $group->last_error = null;
        $group->save();
        $group->ensureContact();
    }

    protected function deleted(WhatsAppGroup $group, array $event): void
    {
        if (! empty($event['errors'])) {
            $group->update(['last_error' => mb_substr((string) ($event['errors'][0]['message'] ?? 'Meta no pudo eliminar el grupo.'), 0, 500)]);

            return;
        }
        $group->update(['status' => 'deleted', 'invite_link' => null, 'join_requests' => []]);
    }

    protected function joined(WhatsAppGroup $group, array $event): void
    {
        $group->addParticipants($event['added_participants'] ?? []);
        // Quien entra ya no tiene una solicitud pendiente.
        $ids = collect($event['added_participants'] ?? [])->pluck('wa_id')->filter()->all();
        $group->join_requests = collect($group->join_requests ?? [])->reject(fn ($r) => in_array($r['wa_id'] ?? null, $ids, true))->values()->all();
        $group->save();
    }

    protected function left(WhatsAppGroup $group, array $event): void
    {
        $ids = collect($event['removed_participants'] ?? [])->map(fn ($p) => (string) ($p['wa_id'] ?? $p['input'] ?? ''))->filter()->all();
        $group->removeParticipants($ids);
        $group->save();
    }

    protected function joinRequest(WhatsAppGroup $group, array $event): void
    {
        $id = (string) ($event['join_request_id'] ?? '');
        if ($id === '') {
            return;
        }
        $requests = collect($group->join_requests ?? [])->keyBy('id');
        $requests[$id] = ['id' => $id, 'wa_id' => (string) ($event['wa_id'] ?? ''), 'at' => now()->toDateTimeString()];
        $group->update(['join_requests' => $requests->values()->all()]);

        $this->alerts->send('group_event', 'Quieren entrar a un grupo', '+'.($event['wa_id'] ?? '').' pidió entrar a «'.$group->subject.'».', [
            'url' => route('groups.index', [], false),
            'data' => ['group_id' => $group->id],
        ]);
    }

    protected function joinRequestRevoked(WhatsAppGroup $group, array $event): void
    {
        $id = (string) ($event['join_request_id'] ?? '');
        $group->update(['join_requests' => collect($group->join_requests ?? [])->reject(fn ($r) => ($r['id'] ?? null) === $id)->values()->all()]);
    }

    protected function settings(WhatsAppGroup $group, array $event): void
    {
        $subject = $event['group_subject']['text'] ?? null;
        $description = $event['group_description']['text'] ?? null;
        $group->fill(array_filter([
            'subject' => $subject !== null ? mb_substr((string) $subject, 0, 128) : null,
            'description' => $description,
        ], fn ($v) => $v !== null))->save();
        if ($subject !== null && $group->contact) {
            $group->contact->update(['nombre_whatsapp' => $group->subject]);
        }
    }

    protected function suspended(WhatsAppGroup $group, bool $on): void
    {
        $group->update(['status' => $on ? 'suspended' : 'active']);
        if ($on) {
            $this->alerts->send('group_event', 'WhatsApp suspendió un grupo', '«'.$group->subject.'» quedó suspendido: no se pueden enviar mensajes hasta que WhatsApp lo libere.', [
                'url' => route('groups.index', [], false),
            ]);
        }
    }
}
