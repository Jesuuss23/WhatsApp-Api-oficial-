<?php

namespace App\Services\System;

use App\Models\Contact;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\DB;

/**
 * Aplica los plazos de conservación configurados en Sistema. Un plazo en 0
 * significa «conservar siempre». Los eventos crudos del webhook de WhatsApp
 * se borran siempre a los 30 días: ya se procesaron y guardan datos personales.
 */
class DataRetention
{
    public const WEBHOOK_EVENTS_DAYS = 30;

    public function __construct(private ContactAnonymizer $anonymizer) {}

    /** @return array<string, int> */
    public function run(): array
    {
        $settings = SystemSetting::current();
        $stats = ['media_files' => 0, 'messages' => 0, 'contacts' => 0, 'webhook_events' => 0];

        if ($days = $settings->retention_media_days) {
            $old = MessageAttachment::whereIn('message_id', Message::where('created_at', '<', now()->subDays($days))->select('id'));
            $stats['media_files'] = $this->anonymizer->deleteAttachments($old);
        }

        if ($days = $settings->retention_messages_days) {
            $limit = now()->subDays($days);
            $stats['media_files'] += $this->anonymizer->deleteAttachments(
                MessageAttachment::whereIn('message_id', Message::where('created_at', '<', $limit)->select('id'))
            );
            do {
                $deleted = Message::where('created_at', '<', $limit)->limit(1000)->delete();
                $stats['messages'] += $deleted;
            } while ($deleted > 0);

            // Lo que vio la IA en esos turnos también es texto del cliente.
            DB::table('ai_turns')->where('created_at', '<', $limit)->whereNotNull('input')
                ->update(['input' => null, 'tool_calls' => null, 'reply' => null]);
        }

        if ($days = $settings->retention_closed_contacts_days) {
            $limit = now()->subDays($days);
            Contact::where('whatsapp_id', 'not like', 'anon-%')
                ->where('updated_at', '<', $limit)
                ->whereDoesntHave('conversations', fn ($q) => $q->where('updated_at', '>=', $limit))
                ->whereDoesntHave('orders', fn ($q) => $q->whereNotIn('status', ['entregado', 'cancelado', 'rechazado']))
                ->chunkById(100, function ($contacts) use (&$stats) {
                    foreach ($contacts as $contact) {
                        $this->anonymizer->anonymize($contact);
                        $stats['contacts']++;
                    }
                });
        }

        $stats['webhook_events'] = DB::table('whatsapp_webhook_events')
            ->where('status', 'processed')
            ->where('created_at', '<', now()->subDays(self::WEBHOOK_EVENTS_DAYS))
            ->delete();

        // Importaciones de productos: el archivo leído solo sirve mientras se revisa.
        DB::table('product_imports')->where('created_at', '<', now()->subDays(self::WEBHOOK_EVENTS_DAYS))->delete();

        $settings->forceFill(['last_pruned_at' => now(), 'last_prune_stats' => $stats])->save();

        return $stats;
    }
}
