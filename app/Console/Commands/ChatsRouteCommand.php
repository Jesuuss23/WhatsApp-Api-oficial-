<?php

namespace App\Console\Commands;

use App\Services\Chat\ChatRouter;
use Illuminate\Console\Command;

/** Cada minuto: asigna los chats en cola (por ejemplo, al empezar un turno) y avisa si alguno espera demasiado. */
class ChatsRouteCommand extends Command
{
    protected $signature = 'chats:route';

    protected $description = 'Asigna a un asesor de turno los chats que esperan en cola';

    public function handle(ChatRouter $router): int
    {
        $n = $router->routeWaiting();
        if ($n) {
            $this->info("Chats asignados: {$n}");
        }

        return self::SUCCESS;
    }
}
