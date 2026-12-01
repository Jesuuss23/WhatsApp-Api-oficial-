<?php

namespace App\Services\Evolution;

use App\Models\PersonalAccount;
use App\Models\PersonalChat;
use Illuminate\Support\Carbon;

/** Trae de Evolution los grupos y chats recientes de un número (destinos para reenviar). */
class PersonalChatSync
{
    public function __construct(protected EvolutionClient $client) {}

    /** @return array{groups: int, chats: int} */
    public function sync(PersonalAccount $account): array
    {
        $groups = 0;
        foreach ($this->client->groups($account) as $g) {
            if (empty($g['id']) || ! str_ends_with((string) $g['id'], '@g.us')) {
                continue;
            }
            PersonalChat::updateOrCreate(
                ['personal_account_id' => $account->id, 'remote_jid' => (string) $g['id']],
                ['is_group' => true, 'name' => isset($g['subject']) ? mb_substr((string) $g['subject'], 0, 255) : null],
            );
            $groups++;
        }

        // Los chats sueltos dependen de que el servidor guarde mensajes: si falla, quedan los grupos.
        $chats = 0;
        try {
            $list = $this->client->chats($account);
        } catch (EvolutionException) {
            $list = [];
        }
        foreach ($list as $c) {
            $jid = (string) ($c['remoteJid'] ?? '');
            if ($jid === '' || ! preg_match('/@(s\.whatsapp\.net|lid)$/', $jid)) {
                continue; // grupos ya tratados; estados, difusiones y canales no son destinos
            }
            PersonalChat::updateOrCreate(
                ['personal_account_id' => $account->id, 'remote_jid' => $jid],
                array_filter([
                    'is_group' => false,
                    'name' => isset($c['pushName']) && $c['pushName'] !== '' ? mb_substr((string) $c['pushName'], 0, 255) : null,
                    'last_activity_at' => ! empty($c['updatedAt']) ? rescue(fn () => Carbon::parse($c['updatedAt'])->setTimezone(config('app.timezone')), null, false) : null,
                ], fn ($v) => $v !== null),
            );
            $chats++;
        }

        return ['groups' => $groups, 'chats' => $chats];
    }
}
