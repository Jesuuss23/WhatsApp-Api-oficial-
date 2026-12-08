<?php

namespace App\Jobs;

use App\Models\PersonalAccount;
use App\Services\Evolution\EvolutionException;
use App\Services\Evolution\PersonalHistory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** Trae a la bandeja los chats recientes de un número personal y sus últimos mensajes. */
class ImportPersonalHistoryJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(public int $accountId) {}

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(PersonalHistory $history): void
    {
        $account = PersonalAccount::find($this->accountId);
        if (! $account?->isConnected()) {
            return;
        }
        try {
            $history->import($account);
        } catch (EvolutionException $e) {
            $account->forceFill(['last_error' => mb_substr('No se pudo traer el historial: '.$e->getMessage(), 0, 500)])->saveQuietly();
        }
    }
}
