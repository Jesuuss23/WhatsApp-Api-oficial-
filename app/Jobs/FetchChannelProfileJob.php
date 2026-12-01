<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\MetaPage;
use App\Services\Meta\MessengerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Trae el nombre de un cliente nuevo de Messenger o Instagram. */
class FetchChannelProfileJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public int $contactId, public int $pageId) {}

    public function handle(): void
    {
        $contact = Contact::find($this->contactId);
        $page = MetaPage::find($this->pageId);
        if (! $contact || ! $page || filled($contact->nombre_whatsapp) || $contact->isWhatsApp()) {
            return;
        }

        $name = (new MessengerService($page))->profileName($contact->channelUserId(), $contact->channel === 'instagram');
        if ($name) {
            $contact->update(['nombre_whatsapp' => mb_substr($name, 0, 100)]);
            if ($conversation = $contact->conversations()->latest('id')->first()) {
                \App\Support\ConversationPresenter::broadcast($conversation);
            }
        }
    }
}
