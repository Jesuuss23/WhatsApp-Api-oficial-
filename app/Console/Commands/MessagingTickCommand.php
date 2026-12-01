<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Messaging\CampaignService;
use App\Services\Messaging\CartReminders;
use App\Services\Messaging\CustomerNotifier;
use Illuminate\Console\Command;

class MessagingTickCommand extends Command
{
    protected $signature = 'messaging:tick';

    protected $description = 'Envía el siguiente grupo de campañas, las encuestas pendientes y los recordatorios de carrito';

    public function handle(CampaignService $campaigns, CustomerNotifier $notifier, CartReminders $carts): int
    {
        $sent = $campaigns->tick();

        $surveys = 0;
        Order::whereNotNull('survey_due_at')->where('survey_due_at', '<=', now())->whereNull('survey_sent_at')
            ->orderBy('survey_due_at')->limit(50)->get()
            ->each(function (Order $order) use ($notifier, &$surveys) {
                $surveys += $notifier->sendSurvey($order)['status'] !== 'skipped' ? 1 : 0;
            });

        $reminders = $carts->run();

        $this->line("Campañas: {$sent} · Encuestas: {$surveys} · Recordatorios: {$reminders}");

        return self::SUCCESS;
    }
}
