<?php

namespace App\Services\WhatsApp;

use App\Services\WhatsAppService;

/**
 * Groups API de la Cloud API (solo cuentas oficiales con insignia, OBA).
 * Grupos de hasta 8 personas; se entra solo con el enlace de invitación.
 * Crear y borrar es asíncrono: el resultado llega por webhook
 * (group_lifecycle_update), con el id del grupo y su enlace.
 */
class GroupsApi extends WhatsAppService
{
    public const MAX_PARTICIPANTS = 8;

    /** @return array<string, mixed> lo que responda Meta (puede venir vacío o con request_id/id). */
    public function create(string $subject, ?string $description, bool $approvalRequired): array
    {
        return $this->post($this->config->phoneNumberId.'/groups', array_filter([
            'messaging_product' => 'whatsapp',
            'subject' => mb_substr(trim($subject), 0, 128),
            'description' => $description ? mb_substr(trim($description), 0, 2048) : null,
            'join_approval_mode' => $approvalRequired ? 'approval_required' : 'auto_approve',
        ]));
    }

    public function info(string $groupId): array
    {
        return $this->get($groupId, ['fields' => 'subject,description,participants,join_approval_mode,suspended,creation_timestamp,total_participant_count']);
    }

    public function inviteLink(string $groupId, bool $reset = false): ?string
    {
        $data = $reset
            ? $this->post($groupId.'/invite_link', ['messaging_product' => 'whatsapp'])
            : $this->get($groupId.'/invite_link');

        return $data['invite_link'] ?? null;
    }

    public function updateSettings(string $groupId, ?string $subject, ?string $description): array
    {
        return $this->post($groupId, array_filter([
            'messaging_product' => 'whatsapp',
            'subject' => $subject !== null ? mb_substr(trim($subject), 0, 128) : null,
            'description' => $description !== null ? mb_substr(trim($description), 0, 2048) : null,
        ], fn ($v) => $v !== null));
    }

    /** @param  list<string>  $waIds */
    public function removeParticipants(string $groupId, array $waIds): array
    {
        return $this->delete($groupId.'/participants', [
            'messaging_product' => 'whatsapp',
            'participants' => array_map(fn ($id) => ['user' => $id], array_slice(array_values($waIds), 0, self::MAX_PARTICIPANTS)),
        ]);
    }

    public function joinRequests(string $groupId): array
    {
        return $this->get($groupId.'/join_requests')['data'] ?? [];
    }

    /** @param  list<string>  $ids */
    public function answerJoinRequests(string $groupId, array $ids, bool $approve): array
    {
        $body = ['messaging_product' => 'whatsapp', 'join_requests' => array_values($ids)];

        return $approve ? $this->post($groupId.'/join_requests', $body) : $this->delete($groupId.'/join_requests', $body);
    }

    public function deleteGroup(string $groupId): array
    {
        return $this->delete($groupId);
    }

    /** Grupos activos del número (para encontrar uno cuyo aviso de creación no llegó). */
    public function list(int $limit = 50): array
    {
        return $this->get($this->config->phoneNumberId.'/groups', ['limit' => $limit])['data']['groups'] ?? [];
    }
}
