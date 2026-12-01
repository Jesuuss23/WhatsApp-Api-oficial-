<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;

class TemplateController extends Controller
{

    public function index(WhatsAppService $ws)
    {
        try {
            $rawTemplates = $ws->getTemplates();

            $templates = collect($rawTemplates)->map(function ($template) {
                $t = (array) $template;

                return [
                    'id'         => $t['id'] ?? $t['name'],
                    'name'       => $t['name'],
                    'language'   => $t['language'] ?? 'es', // Extrae "es" directamente desde la API
                    'category'   => $t['category'] ?? 'UTILITY',
                    'components' => $t['components'] ?? [],
                ];
            });

            return response()->json($templates);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function send(Request $request, $conversationId, WhatsAppService $ws)
    {
        $conversation = Conversation::findOrFail($conversationId);
        $contact = $conversation->contact;
        if ($contact->isGroup() && ! $contact->group?->isLive()) {
            return response()->json(['error' => 'Este grupo ya no existe en WhatsApp.'], 422);
        }
        // En un grupo el destino es el id del grupo.
        $to = $contact->isGroup() ? $contact->channelUserId() : $contact->whatsapp_id;
        $ws = WhatsAppService::forConversation($conversation); // por la línea del chat

        $request->validate([
            'template_name' => 'required|string',
            'language'      => 'required|string|max:10',
            'parameters'    => 'nullable|array',
        ]);

        try {
            $result = $ws->sendTemplate(
                $to,
                $request->template_name,
                $request->language,
                $request->parameters ?? [],
                null,
                $contact->isGroup() ? 'group' : 'individual',
            );

            // Obtener el contenido real de la plantilla
            $templateData = $ws->getTemplateByNameAndLanguage($request->template_name, $request->language);
            $realText = '';
            if ($templateData) {
                $bodyComponent = collect($templateData['components'] ?? [])->firstWhere('type', 'BODY');
                if ($bodyComponent && isset($bodyComponent['text'])) {
                    $realText = $bodyComponent['text'];
                    foreach (($request->parameters ?? []) as $i => $param) {
                        $realText = str_replace('{{' . ($i + 1) . '}}', $param, $realText);
                    }
                }
            }
            if (empty($realText)) {
                $realText = 'Template: ' . $request->template_name;
            }

            $message = \App\Models\Message::create([
                'conversation_id' => $conversation->id,
                'contact_id'      => $conversation->contact_id,
                'user_id'         => auth()->id(),
                'meta_message_id' => $result['messages'][0]['id'] ?? null,
                'whatsapp_account_id' => $ws->config()->account?->id,
                'direccion'       => 'outgoing',
                'tipo'            => 'text',
                'estado'          => 'sent',
                'texto_cuerpo'    => $realText,
            ]);

            $messageData = [
                'id'               => $message->id,
                'conversation_id'  => $message->conversation_id,
                'texto_cuerpo'     => $message->texto_cuerpo,
                'tipo'             => $message->tipo,
                'direccion'        => $message->direccion,
                'created_at'       => $message->created_at,
                'attachment'       => null,
                'location'         => null,
                'reply_to'         => null,
                'urls'             => [],
            ];
            \App\Events\MessageSent::dispatch($messageData);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}