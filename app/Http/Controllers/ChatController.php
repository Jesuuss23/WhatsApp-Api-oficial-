<?php
namespace App\Http\Controllers;
use App\Models\Conversation;
use Illuminate\Support\Facades\Storage;
use App\Models\Message;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use App\Models\Tag;   
use Inertia\Inertia;
use Carbon\Carbon;
use App\Models\MessageRead;
use App\Models\Contact;
use App\Models\PaymentMethod;
use App\Models\DeliveryZone;
use App\Services\WhatsApp\OutboundMessageService;
use App\Support\MessagePresenter;

class ChatController extends Controller
{
    public function index(Request $request)
    {
        $query = Conversation::with([
            'contact.tags',
            'user',                        
            'messages' => function ($query) {
                $query->latest()->limit(1);
            },
            'lastAgentMessage' => function ($query) {   
                $query->where('direccion', 'outgoing')
                    ->whereNotNull('user_id')
                    ->latest()
                    ->limit(1)
                    ->with('user');
            },
        ])
        ->where('estado', '!=', 'cerrada');

        // Filtro por estado (bot / humano)
        if ($request->filled('estado')) {
            if ($request->estado === 'humano') {
                $query->where(function ($q) {
                    $q->where('estado', 'humano')
                    ->orWhere('estado', 'pendiente')
                    ->orWhere('estado', 'en_atencion')
                    ->orWhere('estado', '!=', 'bot');
                });
            } elseif ($request->estado === 'bot') {
                $query->where('estado', 'bot');
            } else {
                $query->where('estado', $request->estado);
            }
        }

        // Filtro por asignación
        if ($request->filled('asignado_a')) {
            if ($request->asignado_a === 'mi') {
                $query->where('user_id', auth()->id());
            } elseif ($request->asignado_a === 'sin_asignar') {
                $query->whereNull('user_id');
            }
        }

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
                $lastAgentMessage = $conversation->lastAgentMessage;

                return [
                    'id'                => $conversation->id,
                    'contact_name'      => $conversation->contact->nombre_whatsapp
                                            ?? $conversation->contact->whatsapp_id,
                    'whatsapp_id'       => $conversation->contact->whatsapp_id,
                    'estado'            => $conversation->estado,
                    'asignado_a'        => $conversation->user ? $conversation->user->nombre : null,
                    'ultimo_agente'     => $lastAgentMessage ? $lastAgentMessage->user->nombre : null,
                    'ultimo_mensaje_agente_hace' => $lastAgentMessage
                                                    ? $lastAgentMessage->created_at->diffForHumans()
                                                    : null,
                    'last_message'      => $lastMessage
                                            ? $this->formatearUltimoMensaje($lastMessage)
                                            : null,
                    'last_time'         => $lastMessage ? $lastMessage->created_at->diffForHumans() : null,
                    'unread_count'      => $conversation->contact->contador_sin_leer,
                    'ultimo_lector_id'  => $conversation->ultimo_lector_id,
                    'tags'              => $conversation->contact->tags->map(fn($tag) => [
                                            'id'        => $tag->id,
                                            'nombre'    => $tag->nombre,
                                            'color_hex' => $tag->color_hex,
                                        ]),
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
                'estado'     => $request->estado ?? null,
                'asignado_a' => $request->asignado_a ?? null,
            ],
        ]);
    }

    // Ver los chats con sus respectivos mensajes 
    public function show($id)
    {
        $conversation = Conversation::with([
            'contact.tags',
            'messages.attachments',
            'messages.location',
            'messages.replyTo',
            'messages.quickReply.archivo',
            'messages.user',
        ])->findOrFail($id);

        $messages = $conversation->messages->map(fn ($message) => MessagePresenter::toArray($message));

        // Ventana de 24 h de WhatsApp: solo se puede escribir texto libre si el
        // cliente escribió en las últimas 24 horas; si no, hay que usar plantilla.
        $lastIncomingAt = $conversation->messages()->where('direccion', 'incoming')->max('created_at');
        $windowExpiresAt = $lastIncomingAt ? \Illuminate\Support\Carbon::parse($lastIncomingAt)->addDay() : null;

        $contactTags = $conversation->contact->tags->map(function ($tag) {
            return [
                'id'        => $tag->id,
                'nombre'    => $tag->nombre,
                'color_hex' => $tag->color_hex,
            ];
        });

        // 1. Registrar que este usuario leyó la conversación
        MessageRead::updateOrCreate(
            [
                'conversation_id' => $conversation->id,
                'user_id'         => auth()->id(),
            ],
            [
                'read_at' => now(),
            ]
        );
        \App\Jobs\MarkMessagesAsReadJob::dispatch($conversation->id);
        $contact = $conversation->contact;
        $contact->update(['contador_sin_leer' => 0]);
        $conversation->update(['ultimo_lector_id' => auth()->id()]);

        // 2. Avisar en tiempo real a todos los que estén mirando la lista de conversaciones
        $lastMessage = $conversation->messages()->latest()->first();
        $lastAgentMessage = $conversation->lastAgentMessage;

        \App\Events\ConversationUpdated::dispatch([
            'id'                         => $conversation->id,
            'contact_name'               => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
            'whatsapp_id'                => $contact->whatsapp_id,
            'estado'                     => $conversation->estado,
            'asignado_a'                 => $conversation->user ? $conversation->user->nombre : null,
            'ultimo_agente'              => $lastAgentMessage ? $lastAgentMessage->user->nombre : null,
            'ultimo_mensaje_agente_hace' => $lastAgentMessage ? $lastAgentMessage->created_at->diffForHumans() : null,
            'last_message'               => $lastMessage ? $this->formatearUltimoMensaje($lastMessage) : null,
            'last_time'                  => $lastMessage ? $lastMessage->created_at->diffForHumans() : null,
            'unread_count'               => 0,
            'ultimo_lector_id'           => auth()->id(),
            'tags'                       => $contact->tags->map(fn($t) => [
                'id'        => $t->id,
                'nombre'    => $t->nombre,
                'color_hex' => $t->color_hex,
            ]),
        ]);

        $paymentMethods = PaymentMethod::where('is_active', true)->get();
        $deliveryZones = DeliveryZone::where('is_active', true)->get();
        
        // Cargar lista liviana para el panel lateral izquierdo estilo WhatsApp Web
        $conversations = Conversation::with(['contact', 'messages' => fn($q) => $q->latest()->limit(1)])
            ->orderBy('updated_at', 'desc')
            ->get()
            ->map(fn($c) => [
                'id'           => $c->id,
                'contact_name' => $c->contact->nombre_whatsapp ?? $c->contact->whatsapp_id ?? 'Cliente',
                'estado'       => $c->estado,
                'last_message' => $c->messages->first()?->texto_cuerpo ?? 'Multimedia / Archivo',
                'unread_count' => $c->contact->contador_sin_leer ?? 0,
            ]);

        return Inertia::render('Chat/Show', [
            'conversation' => [
                'id'            => $conversation->id,
                'contact_id'    => $conversation->contact->id,
                'contact_name'  => $conversation->contact->nombre_whatsapp 
                                    ?? $conversation->contact->whatsapp_id,
                'estado'        => $conversation->estado,
                'window_expires_at' => $windowExpiresAt?->toIso8601String(),
                'window_open'   => $windowExpiresAt?->isFuture() ?? false,
            ],
            'messages'       => $messages,
            'contactTags'    => $contactTags,
            'paymentMethods' => $paymentMethods,
            'deliveryZones'  => $deliveryZones, 
            'contact'        => $conversation->contact,
            'conversations'  => $conversations, // <-- Propiedad agregada para el panel lateral
        ]);
    }

    /**
     * Registra un mensaje del asesor y lo manda a la cola de envío.
     *
     * Responde al instante con el mensaje en estado "pendiente"; el estado real
     * (enviado, entregado, leído o fallido) llega después por tiempo real.
     * Repetir la petición con el mismo client_id devuelve el mismo mensaje.
     */
    public function send(Request $request, $id, OutboundMessageService $outbound)
    {
        $conversation = Conversation::with('contact')->findOrFail($id);
        $contact = $conversation->contact;

        $validated = $request->validate([
            'client_id' => ['nullable', 'uuid'],
            'tipo'      => ['nullable', 'in:text,image,video,audio,sticker,document'],
            'message'   => ['nullable', 'string', 'max:4096'],
            'file'      => ['nullable', 'file', \App\Support\Uploads::MIMES, 'max:16384'],
            'file_url'  => ['nullable', 'string', 'max:2048'],
            'reply_to'  => ['nullable', 'integer'],
        ]);

        $tipo = $validated['tipo'] ?? 'text';
        $data = ['type' => $tipo, 'reply_to_message_id' => $validated['reply_to'] ?? null];

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $data += [
                'media_path' => $file->store('uploads/sending', 'public'),
                'mime_type'  => $file->getMimeType(),
                'filename'   => $file->getClientOriginalName(),
                'size'       => $file->getSize(),
                'caption'    => $validated['message'] ?? null,
            ];
            if ($tipo === 'text') {
                $data['type'] = 'document';
            }
        } elseif (! empty($validated['file_url'])) {
            // Solo archivos de nuestro propio almacenamiento (galería del servidor).
            $prefix = rtrim(asset('storage'), '/').'/';
            $path = str_starts_with($validated['file_url'], $prefix) ? substr($validated['file_url'], strlen($prefix)) : null;

            if (! $path || str_contains($path, '..') || ! Storage::disk('public')->exists($path)) {
                return response()->json(['message' => 'El archivo seleccionado no existe.'], 422);
            }

            $data += [
                'media_path' => $path,
                'mime_type'  => Storage::disk('public')->mimeType($path) ?: null,
                'filename'   => basename($path),
                'caption'    => $validated['message'] ?? null,
            ];
            if ($tipo === 'text') {
                $data['type'] = 'document';
            }
        } else {
            if (blank($validated['message'] ?? null)) {
                return response()->json(['message' => 'Escribe un mensaje.'], 422);
            }
            $data['type'] = 'text';
            $data['text'] = $validated['message'];
        }

        [$message, $created] = $outbound->queue($conversation, $data, $request->user(), $validated['client_id'] ?? null);

        $payload = MessagePresenter::toArray($message);

        if ($created) {
            $this->afterAgentMessage($conversation, $message);
            \App\Events\MessageSent::dispatch($payload);
        }

        return response()->json(['message' => $payload], $created ? 201 : 200);
    }

    /**
     * Reintenta un mensaje que quedó en "No se envió".
     */
    public function retry(Message $message, OutboundMessageService $outbound)
    {
        if (! $outbound->retry($message)) {
            return response()->json(['message' => 'Este mensaje no se puede reintentar.'], 422);
        }

        return response()->json(['message' => MessagePresenter::toArray($message->fresh())]);
    }

    /**
     * Etiquetado automático, lectura y actualización de la bandeja tras un mensaje del asesor.
     */
    protected function afterAgentMessage(Conversation $conversation, Message $message): void
    {
        $contact = $conversation->contact;

        if ($message->texto_cuerpo) {
            $tagId = (new \App\Services\ApplyAutomaticTaggingRule())->apply($message->texto_cuerpo, 'outgoing');
            if ($tagId) {
                $contact->tags()->syncWithoutDetaching([$tagId]);
            }
        }

        if ($tag24 = Tag::where('nombre', '24H')->first()) {
            $contact->tags()->detach($tag24->id);
        }

        // Quien escribe, por definición, acaba de leer la conversación.
        $conversation->update(['ultimo_lector_id' => auth()->id()]);

        $lastAgentMessage = $conversation->lastAgentMessage()->first();

        \App\Events\ConversationUpdated::dispatch([
            'id'                         => $conversation->id,
            'contact_name'               => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
            'whatsapp_id'                => $contact->whatsapp_id,
            'estado'                     => $conversation->estado,
            'asignado_a'                 => $conversation->user?->nombre,
            'ultimo_agente'              => $lastAgentMessage?->user?->nombre,
            'ultimo_mensaje_agente_hace' => $lastAgentMessage?->created_at?->diffForHumans(),
            'last_message'               => $this->formatearUltimoMensaje($message),
            'last_time'                  => $message->created_at->diffForHumans(),
            'unread_count'               => $contact->contador_sin_leer,
            'ultimo_lector_id'           => auth()->id(),
            'tags'                       => $contact->tags()->get()->map(fn ($t) => [
                'id'        => $t->id,
                'nombre'    => $t->nombre,
                'color_hex' => $t->color_hex,
            ]),
        ]);
    }

    private function formatearUltimoMensaje($message): string
    {
        $texto = $message->texto_cuerpo ?? 'Archivo enviado';

        if ($message->direccion === 'outgoing') {
            $nombre = $message->user->nombre ?? 'Tú';
            return $nombre . ': ' . $texto;
        }

        return 'Cliente: ' . $texto;
    }

    public function forward(Request $request, $id)
    {
        $originalConversation = Conversation::findOrFail($id);
        $originalMessage = $originalConversation->messages()->with('attachments')->findOrFail($request->message_id);

        $request->validate([
            'target_contact_ids'   => 'required|array|min:1',
            'target_contact_ids.*' => 'exists:contacts,id',
        ]);

        $whatsappService = new WhatsAppService();
        $contacts = Contact::whereIn('id', $request->target_contact_ids)->get();

        foreach ($contacts as $contact) {
            $targetConversation = Conversation::where('contact_id', $contact->id)
                ->where('estado', '!=', 'cerrada')
                ->first();

            if (!$targetConversation) {
                $targetConversation = Conversation::create([
                    'contact_id' => $contact->id,
                    'estado'     => 'bot',
                ]);
            }

            $attachment = $originalMessage->attachments->first();
            $fileUrl = $attachment ? asset('storage/' . $attachment->ruta_archivo) : null;
            $result = null;

            try {
                switch ($originalMessage->tipo) {
                    case 'text':
                        $result = $whatsappService->sendText($contact->whatsapp_id, $originalMessage->texto_cuerpo);
                        break;
                    case 'image':
                    case 'sticker':
                        if ($fileUrl) {
                            $result = $whatsappService->sendImage($contact->whatsapp_id, $fileUrl, $originalMessage->texto_cuerpo);
                        }
                        break;
                    case 'audio':
                        if ($fileUrl) {
                            $result = $whatsappService->sendAudio($contact->whatsapp_id, $fileUrl);
                        }
                        break;
                    case 'video':
                        if ($fileUrl) {
                            $result = $whatsappService->sendVideo($contact->whatsapp_id, $fileUrl, $originalMessage->texto_cuerpo);
                        }
                        break;
                    case 'document':
                        if ($fileUrl) {
                            $result = $whatsappService->sendDocument($contact->whatsapp_id, $fileUrl, $attachment->ruta_archivo);
                        }
                        break;
                }

                $metaMessageId = $result['messages'][0]['id'] ?? null;

                $newMessage = Message::create([
                    'conversation_id' => $targetConversation->id,
                    'contact_id'      => $contact->id,
                    'user_id'         => auth()->id(),
                    'meta_message_id' => $metaMessageId,
                    'direccion'       => 'outgoing',
                    'tipo'            => $originalMessage->tipo,
                    'estado'          => 'sent',
                    'texto_cuerpo'    => $originalMessage->texto_cuerpo,
                ]);

            if ($attachment) {
                \App\Models\MessageAttachment::create([
                    'message_id'    => $newMessage->id,
                    'meta_media_id' => $attachment->meta_media_id,
                    'ruta_archivo'  => $attachment->ruta_archivo,
                    'mime_type'     => $attachment->mime_type,
                    'tamano_bytes'  => $attachment->tamano_bytes,
                ]);
            }

                $newMessage->load('attachments', 'location');
                $messageData = [
                    'id'               => $newMessage->id,
                    'conversation_id'  => $newMessage->conversation_id,
                    'texto_cuerpo'     => $newMessage->texto_cuerpo,
                    'tipo'             => $newMessage->tipo,
                    'direccion'        => $newMessage->direccion,
                    'created_at'       => $newMessage->created_at,
                    'attachment'       => $newMessage->attachments->first() ? [
                        'url'       => asset('storage/' . $newMessage->attachments->first()->ruta_archivo),
                        'mime_type' => $newMessage->attachments->first()->mime_type,
                        'ruta'      => $newMessage->attachments->first()->ruta_archivo,
                    ] : null,
                    'location'         => $newMessage->location ? $newMessage->location->toArray() : null,
                ];
                \App\Events\MessageSent::dispatch($messageData);

                $targetConversation->touch();
                $lastMsg = $targetConversation->messages()->latest()->first();
                \App\Events\ConversationUpdated::dispatch([
                    'id'                        => $targetConversation->id,
                    'contact_name'              => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
                    'whatsapp_id'               => $contact->whatsapp_id,
                    'estado'                    => $targetConversation->estado,
                    'asignado_a'                => $targetConversation->user ? $targetConversation->user->nombre : null,
                    'ultimo_agente'             => auth()->user()->nombre,
                    'ultimo_mensaje_agente_hace'=> 'ahora',
                    'last_message'              => 'Tú: ' . ($newMessage->texto_cuerpo ?? 'Archivo'),
                    'last_time'                 => now()->diffForHumans(),
                    'unread_count'              => $contact->contador_sin_leer,
                    'ultimo_lector_id'          => auth()->id(),
                    'tags'                      => $contact->tags->map(fn($t) => [
                        'id'        => $t->id,
                        'nombre'    => $t->nombre,
                        'color_hex' => $t->color_hex,
                    ]),
                ]);
            } catch (\Exception $e) {
                \Log::error('Error reenviando mensaje', [
                    'contact_id' => $contact->id,
                    'error'      => $e->getMessage()
                ]);
            }
        }

        return response()->json(['success' => true]);
    }
    public function sendQuickReply(Request $request, $conversationId, OutboundMessageService $outbound)
    {
        $request->validate([
            'quick_reply_id' => ['required', 'integer'],
            'client_id'      => ['nullable', 'uuid'],
        ]);

        $conversation = Conversation::with('contact')->findOrFail($conversationId);
        $quickReply = \App\Models\QuickReply::with(['archivo', 'link'])->findOrFail($request->quick_reply_id);

        $texto = $quickReply->mensaje;
        $data = ['quick_reply_id' => $quickReply->id];

        if (in_array($quickReply->tipo, ['imagen', 'documento'], true)) {
            $archivo = $quickReply->archivo;
            if (! $archivo) {
                return response()->json(['error' => 'Archivo no encontrado para este comando'], 400);
            }
            $data += [
                'type'       => $quickReply->tipo === 'imagen' ? 'image' : 'document',
                'media_path' => $archivo->ruta_archivo,
                'mime_type'  => $archivo->mime_type,
                'filename'   => $archivo->nombre_original,
                'caption'    => $texto ?: null,
            ];
        } elseif ($quickReply->tipo === 'link') {
            if (! $quickReply->link) {
                return response()->json(['error' => 'Link no encontrado para este comando'], 400);
            }
            $data += [
                'type'        => 'text',
                'text'        => $texto ? $texto."\n".$quickReply->link->url : $quickReply->link->url,
                'preview_url' => true,
            ];
        } else {
            $data += ['type' => 'text', 'text' => $texto];
        }

        [$message, $created] = $outbound->queue($conversation, $data, $request->user(), $request->input('client_id'));

        if ($created) {
            $this->afterAgentMessage($conversation, $message);
            \App\Events\MessageSent::dispatch(MessagePresenter::toArray($message));
        }

        return response()->json(['success' => true, 'message' => MessagePresenter::toArray($message)]);
    }
    public function toggleAi(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);

        // Alternar estado: bot ↔ pendiente
        if ($conversation->estado === 'bot') {
            $conversation->update(['estado' => 'pendiente']);
        } else {
            $conversation->update(['estado' => 'bot']);
        }

        return response()->json(['estado' => $conversation->estado]);
    }
public function newConversation(Request $request)
{
    $request->validate([
        'phone'         => 'required|string|max:20',
        'template_name' => 'required|string',
        'language'      => 'required|string|max:10',
        'parameters'    => 'nullable|array',
    ]);

    // Formatear número de teléfono
    $cleanPhone = preg_replace('/[^0-9]/', '', $request->phone);

    // Buscar o crear contacto
    $contact = Contact::firstOrCreate(
        ['whatsapp_id' => $cleanPhone],
        ['nombre_whatsapp' => null]
    );

    // Buscar conversación abierta o crear una nueva
    $conversation = Conversation::where('contact_id', $contact->id)
        ->where('estado', '!=', 'cerrada')
        ->first();

    if (!$conversation) {
        $conversation = Conversation::create([
            'contact_id' => $contact->id,
            'estado'     => 'bot',
        ]);
    }

    // Enviar la plantilla usando el servicio
    $whatsappService = app(WhatsAppService::class);

    try {
        $result = $whatsappService->sendTemplate(
            $contact->whatsapp_id,
            $request->template_name,
            $request->language,
            $request->parameters ?? []
        );

        // Obtener el contenido real de la plantilla desde la API de Meta
        $templateData = $whatsappService->getTemplateByNameAndLanguage($request->template_name, $request->language);
        $realText = '';
        if ($templateData) {
            $bodyComponent = collect($templateData['components'] ?? [])
                ->firstWhere('type', 'BODY');

            if ($bodyComponent && isset($bodyComponent['text'])) {
                $realText = $bodyComponent['text'];
                foreach (($request->parameters ?? []) as $i => $param) {
                    $realText = str_replace('{{' . ($i + 1) . '}}', $param, $realText);
                }
            }
        }

        // Si no se pudo obtener, usar un texto genérico
        if (empty($realText)) {
            $realText = 'Mensaje automático: ' . $request->template_name;
        }

        // Guardar mensaje en BD
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'contact_id'      => $contact->id,
            'user_id'         => auth()->id(),
            'meta_message_id' => $result['messages'][0]['id'] ?? null,
            'direccion'       => 'outgoing',
            'tipo'            => 'text',
            'estado'          => 'sent',
            'texto_cuerpo'    => $realText,
        ]);

        // Emitir eventos en tiempo real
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

        // Actualizar lista de chats
        \App\Events\ConversationUpdated::dispatch([
            'id'                        => $conversation->id,
            'contact_name'              => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
            'whatsapp_id'               => $contact->whatsapp_id,
            'estado'                    => $conversation->estado,
            'asignado_a'                => $conversation->user ? $conversation->user->nombre : null,
            'ultimo_agente'             => auth()->user()->nombre,
            'ultimo_mensaje_agente_hace'=> 'ahora',
            'last_message'              => 'Tú: ' . ($realText ?? 'Template enviado'),
            'last_time'                 => now()->diffForHumans(),
            'unread_count'              => 0,
            'ultimo_lector_id'          => auth()->id(),
            'tags'                      => $contact->tags->map(fn($t) => [
                'id'        => $t->id,
                'nombre'    => $t->nombre,
                'color_hex' => $t->color_hex,
            ]),
        ]);

        return redirect()->route('chat.show', $conversation->id)
            ->with('success', 'Plantilla enviada correctamente.');
    } catch (\Exception $e) {
        \Log::error('Error enviando template en newConversation: ' . $e->getMessage());
        return back()->withErrors(['error' => 'Error al enviar template: ' . $e->getMessage()]);
    }
}
}