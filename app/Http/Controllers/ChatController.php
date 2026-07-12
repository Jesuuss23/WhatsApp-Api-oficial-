<?php

namespace App\Http\Controllers;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use App\Models\Tag;   
use Inertia\Inertia;

class ChatController extends Controller
{
    public function index(Request $request)
    {
        $query = Conversation::with([
            'contact.tags',
            'messages' => function ($query) {
                $query->latest()->limit(1);
            }
        ])
        ->where('estado', '!=', 'cerrada');

        // Filtrar por etiqueta
        if ($request->has('tag_id') && $request->tag_id) {
            $query->whereHas('contact.tags', function ($q) use ($request) {
                $q->where('tags.id', $request->tag_id);
            });
        }

        // Buscar por nombre o número
        if ($request->has('search') && $request->search) {
            $search = $request->search;
            $query->whereHas('contact', function ($q) use ($search) {
                $q->where('nombre_whatsapp', 'like', "%{$search}%")
                ->orWhere('whatsapp_id', 'like', "%{$search}%");
            });
        }

        $conversations = $query->orderByDesc('updated_at')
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
                    'tags'          => $conversation->contact->tags->map(function ($tag) {
                        return [
                            'id'        => $tag->id,
                            'nombre'    => $tag->nombre,
                            'color_hex' => $tag->color_hex,
                        ];
                    }),
                ];
            });

        // Obtener todos los tags para mostrarlos como filtros
        $allTags = \App\Models\Tag::orderBy('nombre')->get(['id', 'nombre', 'color_hex']);

        return Inertia::render('Chat/Index', [
            'conversations' => $conversations,
            'allTags'       => $allTags,
            'filters'       => [
                'tag_id' => $request->tag_id ?? null,
                'search' => $request->search ?? '',
            ],
        ]);
    }
    //Ver los chats con sus respectivos mensajes 
    public function show($id)
    {
        $conversation = Conversation::with([
            'contact.tags',
            'messages.attachments',
            'messages.location'
        ])->findOrFail($id);

        $messages = $conversation->messages->map(function ($message) {

            $attachment = $message->attachments->first();
            $urls = [];
            if ($message->texto_cuerpo) {
                preg_match_all(
                    '#\bhttps?://[^\s()<>]+(?:\([\w\d]+\)|([^[:punct:]\s]|/))#',
                    $message->texto_cuerpo,
                    $matches
                );
                $urls = $matches[0] ?? [];
            }

            return [
                'id'            => $message->id,
                'body'          => $message->texto_cuerpo,
                'tipo'          => $message->tipo,
                'from'          => $message->direccion === 'incoming' ? 'contact' : 'agent',
                'time'          => $message->created_at->format('H:i'),
                'status'        => $message->estado,
                'attachment'    => $attachment ? [
                    'tipo_archivo' => $message->tipo,
                    'ruta'         => $attachment->ruta_archivo,
                    'mime_type'    => $attachment->mime_type,
                    'url'          => $attachment->ruta_archivo ? asset('storage/' . $attachment->ruta_archivo) : null,
                ] : null,
                'location'      => $message->location ? [
                    'latitud'        => $message->location->latitud,
                    'longitud'       => $message->location->longitud,
                    'nombre_lugar'   => $message->location->nombre_lugar,
                    'direccion_lugar'=> $message->location->direccion_lugar,
                ] : null,
            ];
        });

        $contactTags = $conversation->contact->tags->map(function ($tag) {
            return [
                'id'        => $tag->id,
                'nombre'    => $tag->nombre,
                'color_hex' => $tag->color_hex,
            ];
        });

        return Inertia::render('Chat/Show', [
            'conversation' => [
                'id'            => $conversation->id,
                'contact_id'    => $conversation->contact->id,
                'contact_name'  => $conversation->contact->nombre_whatsapp 
                                ?? $conversation->contact->whatsapp_id,
                'estado'        => $conversation->estado,
            ],
            'messages'     => $messages,
            'contactTags'  => $contactTags,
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