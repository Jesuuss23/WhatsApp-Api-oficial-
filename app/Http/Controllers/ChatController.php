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
        ])->findOrFail($id);

        $messages = $conversation->messages->map(function ($message) {

            $attachment = $message->attachments->first();
            if (!$attachment && $message->quickReply && $message->quickReply->archivo) {
                $archivo = $message->quickReply->archivo;
                $attachment = (object) [
                    'ruta_archivo' => $archivo->ruta_archivo,
                    'mime_type'    => $archivo->mime_type,
                    'nombre_original' => $archivo->nombre_original,
                ];
            }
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
                'date'          => $message->created_at->format('Y-m-d'),
                'date_label'    => $message->created_at->format('d/m/Y'),
                'status'        => $message->estado,
                'urls' => $urls,
                'attachment'    => $attachment ? [
                    'tipo_archivo' => $message->tipo,
                    'ruta'         => $attachment->ruta_archivo,
                    'mime_type'    => $attachment->mime_type,
                    'url'          => $attachment->ruta_archivo ? asset('storage/' . $attachment->ruta_archivo) : null,
                    'filename' => $attachment->nombre_original ?: basename($attachment->ruta_archivo),
                ] : null,
                'location'      => $message->location ? [
                    'latitud'        => $message->location->latitud,
                    'longitud'       => $message->location->longitud,
                    'nombre_lugar'   => $message->location->nombre_lugar,
                    'direccion_lugar'=> $message->location->direccion_lugar,
                ] : null,
                'referral_data' => $message->referral_data,
                'reply_to'      => $message->replyTo ? [
                    'id'   => $message->replyTo->id,
                    'body' => $message->replyTo->texto_cuerpo ?? 'Archivo',
                    'from' => $message->replyTo->direccion === 'incoming' ? 'contact' : 'agent',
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
     * Envía un mensaje al cliente (texto o multimedia).
     */
    public function send(Request $request, $id)
    {
        \Log::info('ChatController@send iniciado', [
            'has_file' => $request->hasFile('file'),
            'tipo'     => $request->input('tipo'),
        ]);

        $conversation = Conversation::findOrFail($id);
        $contact = $conversation->contact;

        $whatsappService = new WhatsAppService();
        $result = null;
        $path = null;
        $mimeType = null;
        $tipo = $request->input('tipo', 'text');
        $replyToId = $request->input('reply_to') ?: null;

        // --- Multimedia desde dispositivo/cámara/grabadora ---
        if ($request->hasFile('file')) {
            $request->validate(['file' => 'required|file|'.\App\Support\Uploads::MIMES.'|max:16384']);

            $path = $request->file('file')->store('uploads/sending', 'public');
            $fileUrl = asset('storage/' . $path);
            $mimeType = $request->file('file')->getMimeType();

            // Conversión de audio webm → ogg
            if ($tipo === 'audio') {
                $extension = $request->file('file')->getClientOriginalExtension();
                if ($extension === 'webm' || str_contains($mimeType, 'webm')) {
                    $originalFullPath = Storage::disk('public')->path($path);
                    $convertedPath = str_replace('.webm', '.ogg', $path);
                    $convertedFullPath = Storage::disk('public')->path($convertedPath);

                    \Log::info('Convirtiendo audio con FFmpeg', [
                        'original' => $originalFullPath,
                        'destino'  => $convertedFullPath,
                    ]);

                    $cmd = "ffmpeg -i " . escapeshellarg($originalFullPath)
                         . " -c:a libopus -b:a 64k " . escapeshellarg($convertedFullPath) . " 2>&1";
                    exec($cmd, $output, $returnCode);

                    \Log::info('Resultado FFmpeg', ['code' => $returnCode, 'output' => $output]);

                    if ($returnCode === 0 && file_exists($convertedFullPath)) {
                        $fileUrl = asset('storage/' . $convertedPath);
                        $path = $convertedPath;
                        $mimeType = 'audio/ogg; codecs=opus';
                        unlink($originalFullPath);
                        \Log::info('Audio convertido a OGG exitosamente');
                    } else {
                        \Log::error('FFmpeg falló');
                    }
                }
            }

            switch ($tipo) {
                case 'image':
                    $result = $whatsappService->sendImage($contact->whatsapp_id, $fileUrl, $request->message);
                    break;
                case 'video':
                    $extension = $request->file('file')->getClientOriginalExtension();
                    if ($extension !== 'mp4' || str_contains($mimeType, 'webm')) {
                        $originalFullPath = Storage::disk('public')->path($path);
                        $convertedPath = str_replace(['.webm', '.mkv', '.avi', '.mov'], '.mp4', $path);
                        $convertedFullPath = Storage::disk('public')->path($convertedPath);

                        \Log::info('Convirtiendo video a MP4 con FFmpeg', [
                            'original' => $originalFullPath,
                            'destino'  => $convertedFullPath,
                        ]);
                        $cmd = "ffmpeg -i " . escapeshellarg($originalFullPath)
                            . " -c:v libx264 -preset fast -crf 23 -c:a aac -b:a 128k " . escapeshellarg($convertedFullPath) . " 2>&1";
                        exec($cmd, $output, $returnCode);

                        \Log::info('Resultado FFmpeg video', ['code' => $returnCode, 'output' => $output]);

                        if ($returnCode === 0 && file_exists($convertedFullPath)) {
                            $fileUrl = asset('storage/' . $convertedPath);
                            $path = $convertedPath;
                            $mimeType = 'video/mp4';
                            unlink($originalFullPath); 
                            \Log::info('Video convertido a MP4 exitosamente');
                        } else {
                            \Log::error('FFmpeg falló en la conversión de video');
                        }
                    }
                    $result = $whatsappService->sendVideo($contact->whatsapp_id, $fileUrl, $request->message);
                    break;
                case 'audio':
                    $result = $whatsappService->sendAudio($contact->whatsapp_id, $fileUrl);
                    break;
                case 'sticker':
                    $result = $whatsappService->sendSticker($contact->whatsapp_id, $fileUrl);
                    break;
                default:
                    $result = $whatsappService->sendDocument(
                        $contact->whatsapp_id,
                        $fileUrl,
                        $request->file('file')->getClientOriginalName(),
                        $request->message     
                    );
                    break;
            }
        }
        // --- Archivo desde galería del servidor ---
        elseif ($request->filled('file_url')) {
            $fileUrl = $request->input('file_url');

            switch ($tipo) {
                case 'image':
                    $result = $whatsappService->sendImage($contact->whatsapp_id, $fileUrl, $request->message);
                    break;
                case 'video':
                    $result = $whatsappService->sendVideo($contact->whatsapp_id, $fileUrl, $request->message);
                    break;
                case 'audio':
                    $result = $whatsappService->sendAudio($contact->whatsapp_id, $fileUrl);
                    break;
                case 'sticker':
                    $result = $whatsappService->sendSticker($contact->whatsapp_id, $fileUrl);
                    break;
                default:
                    $result = $whatsappService->sendDocument(
                        $contact->whatsapp_id,
                        $fileUrl,
                        null,                 
                        $request->message      
                    );
                    break;
            }
        }
        // --- Solo texto ---
        else {
            $request->validate(['message' => 'required|string|max:4096']);

            $replyToMetaId = null;
            if ($request->filled('reply_to')) {
                $replyToMessage = Message::find($request->input('reply_to'));
                $replyToMetaId = $replyToMessage?->meta_message_id;
            }

            $result = $whatsappService->sendText($contact->whatsapp_id, $request->message, $replyToMetaId);
        }

        // 1. Guardar el mensaje en la base de datos
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'contact_id'      => $contact->id,
            'user_id'         => auth()->id(),
            'meta_message_id' => $result['messages'][0]['id'] ?? null,
            'direccion'       => 'outgoing',
            'tipo'            => $tipo,
            'estado'          => 'sent',
            'texto_cuerpo'    => $request->message ?? null,
            'reply_to_message_id' => $replyToId,
            'referral_data'   => null,
        ]);


        // 2. Guardar el archivo adjunto (si lo hay) – ¡antes de emitir el evento!
        if ($request->hasFile('file') && $path) {
            \App\Models\MessageAttachment::create([
                'message_id'    => $message->id,
                'meta_media_id' => $result['messages'][0]['id'] ?? null,
                'ruta_archivo'  => $path,
                'nombre_original' => $request->file('file')->getClientOriginalName(),
                'mime_type'     => $mimeType,
                'tamano_bytes'  => $request->file('file')->getSize(),
            ]);
        } elseif ($request->filled('file_url')) {
            $parsedUrl = str_replace(asset('storage/'), '', $request->input('file_url'));
            \App\Models\MessageAttachment::create([
                'message_id'    => $message->id,
                'meta_media_id' => $result['messages'][0]['id'] ?? null,
                'ruta_archivo'  => $parsedUrl,
                'mime_type'     => $mimeType ?? null,
                'tamano_bytes'  => null,
            ]);
        }
        // Aplicar etiquetado automático (outgoing)
        if ($message->texto_cuerpo) {
            $taggingService = new \App\Services\ApplyAutomaticTaggingRule();
            $tagId = $taggingService->apply($message->texto_cuerpo, 'outgoing');
            if ($tagId) {
                $contact->tags()->syncWithoutDetaching([$tagId]);
            }
        }

        // Quien envía un mensaje, por definición, acaba de "leer" la conversación
        $conversation->update(['ultimo_lector_id' => auth()->id()]);
        $conversation->refresh();

        $message->load('attachments', 'location', 'replyTo');
        $urls = [];
        if ($message->texto_cuerpo) {
            preg_match_all('#\bhttps?://[^\s<>()]+(?:\([\w\d]+\)|([^[:punct:]\s]|/))#', $message->texto_cuerpo, $matches);
            $urls = $matches[0] ?? [];
        }
        $messageData = [
            'id'               => $message->id,
            'conversation_id'  => $message->conversation_id,
            'texto_cuerpo'     => $message->texto_cuerpo,
            'tipo'             => $message->tipo,
            'direccion'        => $message->direccion,
            'created_at'       => $message->created_at,
            'reply_to'         => $message->replyTo ? [
                'id'   => $message->replyTo->id,
                'body' => $message->replyTo->texto_cuerpo ?? 'Archivo',
                'from' => $message->replyTo->direccion === 'incoming' ? 'contact' : 'agent',
            ] : null,
            'referral_data' => $message->referral_data,
            'attachment'       => $message->attachments->first() ? [
                'url'       => asset('storage/' . $message->attachments->first()->ruta_archivo),
                'mime_type' => $message->attachments->first()->mime_type,
                'ruta'      => $message->attachments->first()->ruta_archivo,
            ] : null,
            'location'         => $message->location ? $message->location->toArray() : null,
        ];

        // 3. Emitir el evento MessageSent UNA SOLA VEZ con todos los datos
        \App\Events\MessageSent::dispatch($messageData);

        // 4. Emitir evento para actualizar la lista de conversaciones en tiempo real
        $lastMessage = $conversation->messages()->latest()->first();
        $lastAgentMessage = $conversation->lastAgentMessage()->first();

        \App\Events\ConversationUpdated::dispatch([
            'id'                        => $conversation->id,
            'contact_name'              => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
            'whatsapp_id'               => $contact->whatsapp_id,
            'estado'                    => $conversation->estado,
            'asignado_a'                => $conversation->user ? $conversation->user->nombre : null,
            'ultimo_agente'             => $lastAgentMessage ? $lastAgentMessage->user->nombre : null,
            'ultimo_mensaje_agente_hace'=> $lastAgentMessage ? $lastAgentMessage->created_at->diffForHumans() : null,
            'last_message'              => $lastMessage ? $this->formatearUltimoMensaje($lastMessage) : null,
            'last_time'                 => $lastMessage ? $lastMessage->created_at->diffForHumans() : null,
            'unread_count'              => $contact->contador_sin_leer,
            'ultimo_lector_id'          => auth()->id(),
            'referral_data' => $message->referral_data,
            'tags'                      => $contact->tags->map(fn($t) => [
                'id'        => $t->id,
                'nombre'    => $t->nombre,
                'color_hex' => $t->color_hex,
            ]),
        ]);

        \Log::info('ChatController@send finalizado', ['result' => $result]);
        $tag24 = \App\Models\Tag::where('nombre', '24H')->first();
        if ($tag24) {
            $contact->tags()->detach($tag24->id);
        }
        return redirect()->route('chat.show', $id);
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
    public function sendQuickReply(Request $request, $conversationId)
    {
        $conversation = Conversation::findOrFail($conversationId);
        $contact = $conversation->contact;

        $quickReply = \App\Models\QuickReply::with(['archivo', 'link'])->findOrFail($request->quick_reply_id);
        $whatsappService = new WhatsAppService();

        $tipo = $quickReply->tipo;
        $texto = $quickReply->mensaje;
        $result = null;
        $path = null;
        $mimeType = null;
        $tipoMensaje = 'text'; 

        if ($tipo === 'texto') {
            $result = $whatsappService->sendText($contact->whatsapp_id, $texto);
            $tipoMensaje = 'text';

        } elseif (in_array($tipo, ['imagen', 'documento'])) {
            $archivo = $quickReply->archivo;
            if (!$archivo) {
                return response()->json(['error' => 'Archivo no encontrado para este comando'], 400);
            }
            $fileUrl = asset('storage/' . $archivo->ruta_archivo);
            $caption = $texto ?: null;

            if ($tipo === 'imagen') {
                $result = $whatsappService->sendImage($contact->whatsapp_id, $fileUrl, $caption);
                $tipoMensaje = 'image';
            } else {
                $result = $whatsappService->sendDocument($contact->whatsapp_id, $fileUrl, $archivo->nombre_original, $caption);
                $tipoMensaje = 'document';
            }

            $path = $archivo->ruta_archivo;
            $mimeType = $archivo->mime_type;

        } elseif ($tipo === 'link') {
            $link = $quickReply->link;
            if (!$link) {
                return response()->json(['error' => 'Link no encontrado para este comando'], 400);
            }
            $textoEnviar = $texto ? $texto . "\n" . $link->url : $link->url;
            $result = $whatsappService->sendText($contact->whatsapp_id, $textoEnviar, null, true);
            $texto = $textoEnviar; 
            $tipoMensaje = 'text';
            }

        $metaMessageId = $result['messages'][0]['id'] ?? null;

        $message = Message::create([
            'conversation_id' => $conversationId,
            'contact_id'      => $contact->id,
            'user_id'         => auth()->id(),
            'meta_message_id' => $metaMessageId,
            'direccion'       => 'outgoing',
            'tipo'            => $tipoMensaje,
            'estado'          => 'sent',
            'texto_cuerpo'    => $texto,
            'quick_reply_id'  => $quickReply->id,
        ]);

        // Emitir eventos en tiempo real
        $message->load('attachments', 'location');
        $urls = [];
        if ($texto) {
            preg_match_all('#\bhttps?://[^\s<>()]+(?:\([\w\d]+\)|([^[:punct:]\s]|/))#', $texto, $matches);
            $urls = $matches[0] ?? [];
        }
        $attachmentData = null;
        if ($quickReply->archivo) {
            $archivo = $quickReply->archivo;
            $attachmentData = [
                'url'       => asset('storage/' . $archivo->ruta_archivo),
                'mime_type' => $archivo->mime_type,
                'ruta'      => $archivo->ruta_archivo,
                'filename'  => $archivo->nombre_original,
            ];
        }

        $messageData = [
            'id'               => $message->id,
            'conversation_id'  => $message->conversation_id,
            'texto_cuerpo'     => $message->texto_cuerpo,
            'tipo'             => $message->tipo,
            'direccion'        => $message->direccion,
            'created_at'       => $message->created_at,
            'attachment'       => $attachmentData,
            'location'         => $message->location ? $message->location->toArray() : null,
        ];
        \App\Events\MessageSent::dispatch($messageData);

        // Actualizar lista de chats
        $conversation->touch();
        \App\Events\ConversationUpdated::dispatch([
            'id'                        => $conversation->id,
            'contact_name'              => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
            'whatsapp_id'               => $contact->whatsapp_id,
            'estado'                    => $conversation->estado,
            'asignado_a'                => $conversation->user ? $conversation->user->nombre : null,
            'ultimo_agente'             => auth()->user()->nombre,
            'ultimo_mensaje_agente_hace'=> 'ahora',
            'last_message'              => 'Tú: ' . ($texto ?? 'Archivo'),
            'last_time'                 => now()->diffForHumans(),
            'unread_count'              => $contact->contador_sin_leer,
            'ultimo_lector_id'          => auth()->id(),
            'tags'                      => $contact->tags->map(fn($t) => [
                'id'        => $t->id,
                'nombre'    => $t->nombre,
                'color_hex' => $t->color_hex,
            ]),
        ]);

        return response()->json(['success' => true]);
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