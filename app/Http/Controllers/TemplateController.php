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

            // Transformación segura soportando Array u Objeto
            $templates = collect($rawTemplates)->map(function ($template) {
                // Convertimos a array por si viene como stdClass/Objeto
                $t = (array) $template;

                return [
                    'id'         => $t['id'] ?? ($t['name'] ?? 'tpl_' . rand(100, 999)),
                    'name'       => $t['name'] ?? 'Sin nombre',
                    'nombre'     => $t['name'] ?? 'Sin nombre',
                    'language'   => $t['language'] ?? 'en_US', // Mantenemos el código exacto de Meta (ej: 'en_US')
                    'category'   => $t['category'] ?? 'UTILITY',
                    'components' => $t['components'] ?? [],
                ];
            });

            return response()->json($templates);
        } catch (\Throwable $e) {
            // Throwable captura tanto Exceptions como Fatal Errors/TypeErrors
            return response()->json([
                'error' => $e->getMessage(),
                'line'  => $e->getLine()
            ], 500);
        }
    }

    public function send(Request $request, $conversationId, WhatsAppService $ws)
    {
        $conversation = Conversation::findOrFail($conversationId);
        $to = $conversation->contact->whatsapp_id;

        $request->validate([
            'template_name' => 'required|string',
            'language'      => 'required|string|max:10', // Acepta 'en_US', 'es', etc.
            'parameters'    => 'nullable|array',
        ]);

        try {
            $result = $ws->sendTemplate(
                $to,
                $request->template_name,
                $request->language,
                $request->parameters ?? []
            );

            // Guardar mensaje en BD
            $message = \App\Models\Message::create([
                'conversation_id' => $conversation->id,
                'contact_id'      => $conversation->contact_id,
                'user_id'         => auth()->id(),
                'meta_message_id' => $result['messages'][0]['id'] ?? null,
                'direccion'       => 'outgoing',
                'tipo'            => 'template',
                'estado'          => 'sent',
                'texto_cuerpo'    => 'Template: ' . $request->template_name,
            ]);

            // Emitir evento en tiempo real
            \App\Events\MessageSent::dispatch($message->toArray());

            return response()->json(['success' => true]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}