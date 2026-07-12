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
        // Extraer los contactos del payload (vienen en value.contacts)
        $contacts = $payload['entry'][0]['changes'][0]['value']['contacts'] ?? [];

        // Extraer los mensajes
        $messages = $payload['entry'][0]['changes'][0]['value']['messages'] ?? [];

        if (empty($messages)) {
            return;
        }

        foreach ($messages as $message) {
            // Buscar el contacto correspondiente a este mensaje
            $from = $message['from'];
            $contactInfo = collect($contacts)->firstWhere('wa_id', $from);
            $profileName = $contactInfo['profile']['name'] ?? null;

            $this->processMessage($message, $profileName);
        }
    }

    protected function processMessage(array $message, ?string $profileName = null): void
    {
        $from      = $message['from'];
        $messageId = $message['id'];
        $type      = $message['type'];

        // Buscar o crear contacto (ahora actualiza el nombre si viene en el payload)
        $contact = Contact::firstOrCreate(
            ['whatsapp_id' => $from],
            ['nombre_whatsapp' => $profileName]
        );

        // Si el contacto ya existía pero ahora recibimos su nombre, lo actualizamos
        if ($profileName && empty($contact->nombre_whatsapp)) {
            $contact->update(['nombre_whatsapp' => $profileName]);
        }

        // Buscar conversación abierta o crear una
        $conversation = Conversation::where('contact_id', $contact->id)
            ->where('estado', '!=', 'cerrada')
            ->first();

        if (!$conversation) {
            $conversation = Conversation::create([
                'contact_id' => $contact->id,
                'estado'     => 'bot',
            ]);
        }

        // Procesar según tipo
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