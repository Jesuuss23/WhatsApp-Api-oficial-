<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\Log;

class WebhookService
{
    public function process(array $payload): void
    {
        $messages = $payload['entry'][0]['changes'][0]['value']['messages'] ?? [];
        if (empty($messages)) {
            return;
        }

        foreach ($messages as $message) {
            $this->processMessage($message);
        }
    }

    protected function processMessage(array $message): void
    {
        $from      = $message['from'];
        $messageId = $message['id'];
        $type      = $message['type'];

        $contact = Contact::firstOrCreate(
            ['whatsapp_id' => $from],
            ['nombre_whatsapp' => null]
        );

        $conversation = Conversation::where('contact_id', $contact->id)
            ->where('estado', '!=', 'cerrada')
            ->first();

        if (!$conversation) {
            $conversation = Conversation::create([
                'contact_id' => $contact->id,
                'estado'     => 'bot',
            ]);
        }

        if ($type === 'text') {
            Message::create([
                'conversation_id' => $conversation->id,
                'contact_id'      => $contact->id,
                'user_id'         => null,
                'meta_message_id' => $messageId,
                'direccion'       => 'incoming',
                'tipo'            => 'text',
                'estado'          => 'delivered',
                'texto_cuerpo'    => $message['text']['body'],
            ]);

            $contact->touch();
        } else {
            Log::info("Tipo de mensaje no soportado aún: {$type}");
        }
    }
}