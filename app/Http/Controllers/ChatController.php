<?php

namespace App\Http\Controllers;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;   
use Inertia\Inertia;

class ChatController extends Controller
{
    public function index()
    {
        $conversations = Conversation::with([
            'contact',
            'messages' => function ($query) {
                $query->latest()->limit(1);
            }
        ])
        ->where('estado', '!=', 'cerrada')
        ->orderByDesc('updated_at')
        ->get()
        ->map(function ($conversation) {
            $lastMessage = $conversation->messages->first();
            return [
                'id'            => $conversation->id,
                'contact_name'  => $conversation->contact->nombre_whatsapp 
                                   ?? $conversation->contact->whatsapp_id,
                'whatsapp_id'   => $conversation->contact->whatsapp_id,
                'estado'        => $conversation->estado,
                'last_message'  => $lastMessage ? $lastMessage->texto_cuerpo : null,
                'last_time'     => $lastMessage ? $lastMessage->created_at->diffForHumans() : null,
                'unread_count'  => $conversation->contact->contador_sin_leer,
            ];
        });

        return Inertia::render('Chat/Index', [
            'conversations' => $conversations,
        ]);
    }
    //Ver los chats con sus respectivos mensajes 
    public function show($id)
    {
        $conversation = Conversation::with(['contact', 'messages' => function ($query) {
            $query->orderBy('created_at', 'asc');
        }])->findOrFail($id);

        $messages = $conversation->messages->map(function ($message) {
            return [
                'id'     => $message->id,
                'body'   => $message->texto_cuerpo,
                'from'   => $message->direccion === 'incoming' ? 'contact' : 'agent',
                'time'   => $message->created_at->format('H:i'),
                'status' => $message->estado,
            ];
        });

        return Inertia::render('Chat/Show', [
            'conversation' => [
                'id'            => $conversation->id,
                'contact_name'  => $conversation->contact->nombre_whatsapp 
                                   ?? $conversation->contact->whatsapp_id,
                'estado'        => $conversation->estado,
            ],
            'messages' => $messages,
        ]);
    }

    /**
     * Envía un mensaje de texto al cliente.
     */
    public function send(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);
        $contact = $conversation->contact;

        $request->validate([
            'message' => 'required|string|max:4096',
        ]);

        // Llamar al servicio de WhatsApp
        $whatsappService = new WhatsAppService();
        $result = $whatsappService->sendText($contact->whatsapp_id, $request->message);

        // Guardar el mensaje en la base de datos
        Message::create([
            'conversation_id' => $conversation->id,
            'contact_id'      => $contact->id,
            'user_id'         => auth()->id(),
            'meta_message_id' => $result['messages'][0]['id'] ?? null,
            'direccion'       => 'outgoing',
            'tipo'            => 'text',
            'estado'          => 'sent',
            'texto_cuerpo'    => $request->message,
        ]);

        return redirect()->route('chat.show', $id);
    }
}