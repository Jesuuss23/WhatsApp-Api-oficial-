<?php

namespace App\Jobs;

use App\Models\PersonalAccount;
use App\Services\Evolution\EvolutionException;
use App\Services\Evolution\PersonalChatSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** Sincroniza chats y grupos al conectarse un número personal. */
class SyncPersonalChatsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $uniqueFor = 120;

    public function __construct(public int $accountId) {}

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(PersonalChatSync $sync): void
    {
        $account = PersonalAccount::find($this->accountId);
        if ($account?->isConnected()) {
            try {
                $sync->sync($account);
            } catch (EvolutionException) {
                // Se puede pedir a mano con «Sincronizar».
            }
        }
    }
}
