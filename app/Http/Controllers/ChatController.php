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
use App\Support\ConversationPresenter;

class ChatController extends Controller
{
    private const PAGE_SIZE = 50;
    private const MESSAGES_PAGE = 40;

    /** Bandeja sin conversación abierta. */
    public function index(Request $request)
    {
        return Inertia::render('Chat/Inbox', $this->inboxProps($request) + [
            'active' => null,
            'messages' => [],
            'hasMoreMessages' => false,
            'panel' => null,
        ]);
    }

    /** Bandeja con una conversación abierta (lista, chat y ficha del cliente). */
    public function show(Request $request, $id)
    {
        $conversation = Conversation::with(['contact.tags', 'user'])->findOrFail($id);
        // Últimos mensajes; los anteriores se piden al desplazarse hacia arriba.
        $page = $conversation->messages()
            ->with(['attachments', 'location', 'replyTo', 'quickReply.archivo', 'user'])
            ->latest('id')
            ->limit(self::MESSAGES_PAGE + 1)
            ->get();
        $hasMore = $page->count() > self::MESSAGES_PAGE;
        $messages = $page->take(self::MESSAGES_PAGE)->reverse()->values()
            ->map(fn ($message) => MessagePresenter::toArray($message));

        $this->markConversationAsRead($conversation);


        return Inertia::render('Chat/Inbox', $this->inboxProps($request) + [
            'active' => $this->activeConversation($conversation),
            'messages' => $messages,
            'hasMoreMessages' => $hasMore,
            'panel' => fn () => $this->contactPanel($conversation),
            'paymentMethods' => fn () => PaymentMethod::where('is_active', true)->get(),
            'deliveryZones' => fn () => DeliveryZone::where('is_active', true)->get(),
        ]);
    }

    /** Marca como leído un chat que sigue abierto en la bandeja. */
    public function markRead($id)
    {
        $conversation = Conversation::with('contact')->findOrFail($id);
        $this->markConversationAsRead($conversation);

        return response()->json(['ok' => true]);
    }

    private function markConversationAsRead(Conversation $conversation): void
    {
        MessageRead::updateOrCreate(
            ['conversation_id' => $conversation->id, 'user_id' => auth()->id()],
            ['read_at' => now()]
        );
        \App\Jobs\MarkMessagesAsReadJob::dispatch($conversation->id);
        // El contacto guarda el total de todos sus chats: se descuenta solo lo de este.
        $contact = $conversation->contact;
        $contact->update(['contador_sin_leer' => max(0, (int) $contact->contador_sin_leer - (int) $conversation->unread_count)]);
        $conversation->update(['ultimo_lector_id' => auth()->id(), 'unread_count' => 0]);
        ConversationPresenter::broadcast($conversation);
    }

    /** Siguiente página de la lista de conversaciones (desplazamiento infinito). */
    public function list(Request $request)
    {
        $page = max(1, (int) $request->integer('page', 1));
        $items = $this->conversationQuery($request)
            ->skip(($page - 1) * self::PAGE_SIZE)
            ->take(self::PAGE_SIZE + 1)
            ->get();

        return response()->json([
            'items' => $items->take(self::PAGE_SIZE)->map(fn ($c) => ConversationPresenter::listItem($c))->values(),
            'next_page' => $items->count() > self::PAGE_SIZE ? $page + 1 : null,
        ]);
    }

    /**
     * Chats con mensajes sin leer por línea, para las pestañas de la bandeja:
     * líneas oficiales (sin línea guardada = la principal) y números personales.
     */
    public function lineCounts(Request $request)
    {
        $rows = Conversation::visibleTo($request->user())
            ->where('estado', '!=', 'cerrada')
            ->where('unread_count', '>', 0)
            ->selectRaw('whatsapp_account_id, personal_account_id, count(*) as total')
            ->groupBy('whatsapp_account_id', 'personal_account_id')
            ->get();
        $default = \App\Models\WhatsAppAccount::current()?->id;
        $official = [];
        $personal = [];
        foreach ($rows as $row) {
            if ($row->personal_account_id) {
                $personal[$row->personal_account_id] = ($personal[$row->personal_account_id] ?? 0) + (int) $row->total;
            } elseif ($line = $row->whatsapp_account_id ?? $default) {
                $official[$line] = ($official[$line] ?? 0) + (int) $row->total;
            }
        }

        // «Todas» cuenta solo la API de WhatsApp; Evolution tiene su propia pestaña.
        return response()->json(['all' => (int) $rows->whereNull('personal_account_id')->sum('total'), 'official' => (object) $official, 'personal' => (object) $personal]);
    }

    /** Mensajes anteriores a un id (al subir en el chat). */
    public function messages(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);
        $before = (int) $request->integer('before');

        $page = $conversation->messages()
            ->with(['attachments', 'location', 'replyTo', 'quickReply.archivo', 'user'])
            ->when($before, fn ($q) => $q->where('id', '<', $before))
            ->latest('id')
            ->limit(self::MESSAGES_PAGE + 1)
            ->get();

        return response()->json([
            'messages' => $page->take(self::MESSAGES_PAGE)->reverse()->values()->map(fn ($m) => MessagePresenter::toArray($m)),
            'has_more' => $page->count() > self::MESSAGES_PAGE,
        ]);
    }

    /** Búsqueda rápida de clientes (Ctrl+K). */
    public function search(Request $request)
    {
        $q = trim((string) $request->query('q'));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';

        return response()->json(
            Conversation::with(['contact', 'messages' => fn ($m) => $m->latest('id')->limit(1)])
                ->visibleTo($request->user())
                ->whereHas('contact', fn ($c) => $c->where('nombre_whatsapp', 'like', $like)
                    ->orWhere('nombre_personalizado', 'like', $like)
                    ->orWhere('whatsapp_id', 'like', $like))
                ->orderByRaw("case when estado = 'cerrada' then 1 else 0 end")
                ->latest('updated_at')
                ->limit(8)
                ->get()
                ->map(fn ($c) => [
                    'id' => $c->id,
                    'name' => ConversationPresenter::contactName($c->contact),
                    'phone' => $c->contact->whatsapp_id,
                    'last' => $c->messages->first() ? ConversationPresenter::preview($c->messages->first()) : null,
                ])
        );
    }

    /** Asignar la conversación a un asesor (o dejarla sin asignar). */
    public function assign(Request $request, $id)
    {
        $data = $request->validate(['user_id' => ['nullable', 'integer', 'exists:users,id']]);
        $conversation = Conversation::findOrFail($id);
        $userId = $data['user_id'] ?? null;
        $conversation->update(['user_id' => $userId]);
        $conversation->forceFill($userId
            ? ['assigned_at' => now(), 'assigned_by' => 'manual', 'queued_at' => null, 'queue_alerted_at' => null]
            : ['assigned_at' => null, 'assigned_by' => null])->saveQuietly();
        ConversationPresenter::broadcast($conversation);

        return response()->json(['asignado_id' => $conversation->user_id, 'asignado_a' => $conversation->user?->nombre]);
    }

    private function inboxProps(Request $request): array
    {
        return [
            // La lista no se recalcula al cambiar de chat (recarga parcial de Inertia).
            'conversations' => fn () => $this->firstPage($request),
            'allTags' => fn () => Tag::orderBy('nombre')->get(['id', 'nombre', 'color_hex']),
            'agents' => fn () => \App\Models\User::where('activo', true)->orderBy('nombre')->get()
                ->filter(fn ($u) => in_array('chat', $u->abilities(), true))
                ->map(fn ($u) => ['id' => $u->id, 'name' => trim($u->nombre.' '.$u->apellido) ?: $u->name])
                ->values(),
            'routing' => fn () => app(ChatRoutingController::class)->status($request->user()),
            'filters' => [
                'tag_id' => $request->integer('tag_id') ?: null,
                'search' => (string) $request->query('search', ''),
                'estado' => $request->query('estado'),
                'asignado_a' => $request->query('asignado_a'),
                'no_leidos' => $request->boolean('no_leidos'),
                'linea' => $request->query('linea') === 'api' ? 'api' : ($request->integer('linea') ?: null),
                'personal' => $request->query('personal') === 'todos' ? 'todos' : ($request->integer('personal') ?: null),
                'canal' => in_array($request->query('canal'), ['whatsapp', 'messenger', 'instagram', 'group'], true) ? $request->query('canal') : null,
            ],
        ];
    }

    private function firstPage(Request $request): array
    {
        $items = $this->conversationQuery($request)->take(self::PAGE_SIZE + 1)->get();

        return [
            'items' => $items->take(self::PAGE_SIZE)->map(fn ($c) => ConversationPresenter::listItem($c))->values(),
            'next_page' => $items->count() > self::PAGE_SIZE ? 2 : null,
        ];
    }

    private function conversationQuery(Request $request)
    {
        $query = Conversation::with([
            'contact.tags',
            'user',
            'personalAccount',
            'messages' => fn ($q) => $q->latest('id')->limit(1),
        ])->select('conversations.*')->selectRaw(Conversation::otherLinesSql().' as other_lines')
            ->visibleTo($request->user())->where('estado', '!=', 'cerrada');

        match ($request->query('estado')) {
            'bot' => $query->where('estado', 'bot'),
            'humano' => $query->where('estado', '!=', 'bot'),
            default => null,
        };

        match ($request->query('asignado_a')) {
            'mi' => $query->where('user_id', auth()->id()),
            'sin_asignar' => $query->whereNull('user_id'),
            default => null,
        };

        if (in_array($canal = $request->query('canal'), ['whatsapp', 'messenger', 'instagram', 'group'], true)) {
            $query->whereHas('contact', fn ($c) => $c->where('channel', $canal));
        }

        // «api» = cualquier línea oficial (no los números personales).
        if ($request->query('linea') === 'api') {
            $query->whereNull('personal_account_id');
        } elseif ($lineId = $request->integer('linea')) {
            // Los chats sin línea guardada van por la principal.
            $isDefault = \App\Models\WhatsAppAccount::current()?->id === $lineId;
            $query->whereNull('personal_account_id')
                ->where(fn ($q) => $q->where('whatsapp_account_id', $lineId)->when($isDefault, fn ($q) => $q->orWhereNull('whatsapp_account_id')));
        }

        // Número personal (Evolution); «todos» = cualquiera de los que ve el usuario.
        // Sin elegir uno, la bandeja («Todas») muestra solo los chats de la API de WhatsApp.
        if ($personal = $request->query('personal')) {
            $personal === 'todos'
                ? $query->whereNotNull('personal_account_id')
                : $query->where('personal_account_id', (int) $personal);
        } else {
            $query->whereNull('personal_account_id');
        }

        if ($request->boolean('no_leidos')) {
            $query->where('unread_count', '>', 0);
        }

        if ($tagId = $request->integer('tag_id')) {
            $query->whereHas('contact.tags', fn ($q) => $q->where('tags.id', $tagId));
        }

        if ($search = trim((string) $request->query('search'))) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
            $query->where(fn ($q) => $q
                ->whereHas('contact', fn ($c) => $c->where('nombre_whatsapp', 'like', $like)
                    ->orWhere('nombre_personalizado', 'like', $like)
                    ->orWhere('whatsapp_id', 'like', $like))
                ->orWhereHas('messages', fn ($m) => $m->where('texto_cuerpo', 'like', $like)));
        }

        return $query->orderByDesc('updated_at')->orderByDesc('id');
    }

    private function activeConversation(Conversation $conversation): array
    {
        // Ventana de 24 h de WhatsApp: solo se puede escribir texto libre si el
        // cliente escribió en las últimas 24 horas; si no, hay que usar plantilla.
        $lastIncomingAt = $conversation->messages()->where('direccion', 'incoming')->max('created_at');
        $windowExpiresAt = $lastIncomingAt ? \Illuminate\Support\Carbon::parse($lastIncomingAt)->addDay() : null;
        $personal = (bool) $conversation->personal_account_id;

        return [
            'id' => $conversation->id,
            'contact_id' => $conversation->contact->id,
            'contact_name' => ConversationPresenter::contactName($conversation->contact),
            'whatsapp_id' => $conversation->contact->whatsapp_id,
            'estado' => $conversation->estado,
            'asignado_id' => $conversation->user_id,
            'asignado_a' => $conversation->user?->nombre,
            'line_id' => $conversation->whatsapp_account_id,
            'personal_line_id' => $conversation->personal_account_id,
            'personal_line' => $conversation->personalAccount?->name,
            // El mismo cliente también habló por otros números: cada uno es otro chat.
            'other_lines' => $conversation->otherLines(auth()->user()),
            'channel' => $conversation->contact->channel ?? 'whatsapp',
            // Un número personal no tiene ventana de 24 h ni plantillas.
            'window_expires_at' => $personal ? null : $windowExpiresAt?->toIso8601String(),
            'window_open' => $personal || ($windowExpiresAt?->isFuture() ?? false),
            'tags' => $conversation->contact->tags->map(fn ($t) => ['id' => $t->id, 'nombre' => $t->nombre, 'color_hex' => $t->color_hex])->values(),
        ];
    }

    /** Ficha del cliente: datos, pedidos, notas y actividad. */
    private function contactPanel(Conversation $conversation): array
    {
        $contact = $conversation->contact;
        $statuses = config('flows.order_statuses');
        $orders = $contact->orders()->latest()->limit(10)->get();

        return [
            'contact' => [
                'id' => $contact->id,
                'whatsapp_id' => $contact->whatsapp_id,
                'nombre_whatsapp' => $contact->nombre_whatsapp,
                'nombre_personalizado' => $contact->nombre_personalizado,
                'created_at' => $contact->created_at?->toIso8601String(),
                'marketing' => ! $contact->marketing_opt_out_at,
                'opt_out_source' => $contact->opt_out_source,
                'opt_out_at' => $contact->marketing_opt_out_at?->toIso8601String(),
                // Solo si la sincronización con Google Contacts está activa.
                'google' => \App\Models\GoogleContactsSetting::active() ? [
                    'synced' => filled($contact->google_resource_name),
                    'synced_at' => $contact->google_synced_at?->toIso8601String(),
                    'error' => $contact->google_error,
                ] : null,
            ],
            'stats' => [
                'orders' => $contact->orders()->count(),
                'spent' => (float) $contact->orders()->where('status', 'entregado')->sum('total'),
                'conversations' => $contact->conversations()->count(),
                'first_seen' => $contact->created_at?->toIso8601String(),
            ],
            'stage' => \App\Services\Ai\AiInsights::stageFor($conversation),
            'orders' => $orders->map(fn ($o) => [
                'id' => $o->id,
                'total' => (float) $o->total,
                'status' => $o->status,
                'status_label' => $statuses[$o->status] ?? ucfirst(str_replace('_', ' ', $o->status)),
                'details' => \Illuminate\Support\Str::limit((string) $o->order_details, 80),
                'rating' => $o->rating,
                'fulfillment' => $o->fulfillment_status ? (\App\Services\Orders\OrderFulfillment::STATUSES[$o->fulfillment_status] ?? $o->fulfillment_status) : null,
                'fulfillment_note' => $o->fulfillment_note,
                'fulfillment_cancelled' => $o->fulfillment_status === 'cancelado',
                'external_ref' => $o->external_ref,
                'created_at' => $o->created_at?->toIso8601String(),
            ]),
            'notes' => $contact->notes()->with('user')->limit(30)->get()->map(fn ($n) => [
                'id' => $n->id,
                'body' => $n->body,
                'author' => $n->user?->nombre ?? 'Sistema',
                'mine' => $n->user_id === auth()->id(),
                'created_at' => $n->created_at?->toIso8601String(),
            ]),
        ];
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
                // Por contenido: subir dos veces el mismo archivo no lo duplica en disco.
                'media_path' => \App\Support\MediaStore::putUpload($file, \App\Support\MediaStore::OFFICIAL, 'sending'),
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
            $path = \App\Support\MediaStore::pathFromUrl($validated['file_url']);

            if (! $path || ! \App\Support\MediaStore::exists($path)) {
                return response()->json(['message' => 'El archivo seleccionado no existe.'], 422);
            }

            $data += [
                'media_path' => $path,
                'mime_type'  => \App\Support\MediaStore::file($path)?->mime_type ?: (\App\Support\MediaStore::disk($path)->mimeType($path) ?: null),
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

        ConversationPresenter::broadcast($conversation, $message);
    }

    public function forward(Request $request, $id, OutboundMessageService $outbound)
    {
        $originalConversation = Conversation::findOrFail($id);
        $originalMessage = $originalConversation->messages()->with('attachments')->findOrFail($request->message_id);

        $request->validate([
            'target_contact_ids'   => 'required|array|min:1|max:20',
            'target_contact_ids.*' => 'exists:contacts,id',
        ]);

        $data = self::forwardPayload($originalMessage);
        if (! $data) {
            return response()->json(['message' => 'Este mensaje no se puede reenviar.'], 422);
        }

        $sent = 0;
        foreach (Contact::whereIn('id', $request->target_contact_ids)->get() as $contact) {
            if (! $contact->isWhatsApp()) {
                continue; // reenviar solo por WhatsApp: en Messenger/Instagram la ventana suele estar cerrada
            }
            $targetConversation = Conversation::openFor($contact->id)
                ?? Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);

            // Pasa por la cola normal (reintentos, estados) y reutiliza el archivo original: no se copia.
            [$message, $created] = $outbound->queue($targetConversation, $data, $request->user());
            if ($created) {
                \App\Events\MessageSent::dispatch(MessagePresenter::toArray($message));
                ConversationPresenter::broadcast($targetConversation);
                $sent++;
            }
        }

        return response()->json(['success' => true, 'sent' => $sent]);
    }

    /**
     * Lo que se reenvía de un mensaje: su texto o su archivo, con la ruta del
     * archivo que ya existe (nunca una copia).
     *
     * @return array{type: string, text?: ?string, caption?: ?string, media_path?: string, mime_type?: ?string, filename?: ?string}|null
     */
    public static function forwardPayload(Message $message): ?array
    {
        $attachment = $message->attachments->first();
        $type = $message->tipo === 'sticker' ? 'image' : $message->tipo;

        if ($attachment?->ruta_archivo && in_array($type, ['image', 'video', 'audio', 'document'], true)) {
            return [
                'type' => $type,
                'caption' => $type === 'audio' ? null : $message->texto_cuerpo,
                'media_path' => $attachment->ruta_archivo,
                'mime_type' => $attachment->mime_type,
                'filename' => $attachment->nombre_original ?: basename($attachment->ruta_archivo),
                'size' => $attachment->tamano_bytes,
            ];
        }
        if (filled($message->texto_cuerpo) && ! in_array($type, ['image', 'video', 'audio', 'document'], true)) {
            return ['type' => 'text', 'text' => $message->texto_cuerpo];
        }

        return null;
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
    // Desde un número personal (Evolution) no hacen falta plantillas: se escribe texto libre.
    if ($request->filled('personal_account_id')) {
        return $this->newPersonalConversation($request);
    }

    $request->validate([
        'phone'         => 'required|string|max:20',
        'template_name' => 'required|string',
        'language'      => 'required|string|max:10',
        'parameters'    => 'nullable|array',
        'whatsapp_account_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('whatsapp_accounts', 'id')->where('is_active', true)],
    ]);

    // Formatear número de teléfono
    $cleanPhone = preg_replace('/[^0-9]/', '', $request->phone);

    // Buscar o crear contacto
    $contact = Contact::firstOrCreate(
        ['whatsapp_id' => $cleanPhone],
        ['nombre_whatsapp' => null]
    );

    // Chat abierto por la línea oficial (los de números personales son otros chats).
    $conversation = Conversation::openFor($contact->id);

    if (!$conversation) {
        $conversation = Conversation::create([
            'contact_id'          => $contact->id,
            'estado'              => 'bot',
            'whatsapp_account_id' => $request->integer('whatsapp_account_id') ?: null,
        ]);
    } elseif ($request->filled('whatsapp_account_id')) {
        // La plantilla abre la ventana de 24 h en la línea elegida: el chat sigue por ella.
        $conversation->forceFill(['whatsapp_account_id' => $request->integer('whatsapp_account_id')])->saveQuietly();
    }

    // Enviar la plantilla por la línea del chat
    $whatsappService = WhatsAppService::forConversation($conversation);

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
            'whatsapp_account_id' => $whatsappService->config()->account?->id,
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
        ConversationPresenter::broadcast($conversation, $message);

        return redirect()->route('chat.show', $conversation->id)
            ->with('success', 'Plantilla enviada correctamente.');
    } catch (\Exception $e) {
        \Log::error('Error enviando template en newConversation: ' . $e->getMessage());
        return back()->withErrors(['error' => 'Error al enviar template: ' . $e->getMessage()]);
    }
}

/** Chat nuevo desde un número personal: el mensaje sale por su cola, con pausa y «escribiendo…». */
protected function newPersonalConversation(Request $request)
{
    $data = $request->validate([
        'phone' => ['required', 'string', 'max:20'],
        'personal_account_id' => ['required', 'integer'],
        'message' => ['required', 'string', 'max:4096'],
    ]);
    $account = \App\Models\PersonalAccount::visibleTo($request->user())->whereKey($data['personal_account_id'])->first();
    if (! $account || ! $account->canUse($request->user())) {
        return back()->withErrors(['personal_account_id' => 'No puedes escribir desde ese número.']);
    }
    if (! $account->isConnected()) {
        return back()->withErrors(['personal_account_id' => "«{$account->name}» no está conectado. Vincúlalo de nuevo con el QR."]);
    }
    $phone = preg_replace('/\D+/', '', $data['phone']);
    if (strlen($phone) < 8 || strlen($phone) > 15) {
        return back()->withErrors(['phone' => 'Escribe el número con código de país, por ejemplo 51987654321.']);
    }

    [$contact, $conversation] = \App\Services\Evolution\PersonalHistory::chatFor($account, $phone, null);
    $conversation->setRelation('contact', $contact);

    [$message, $created] = app(OutboundMessageService::class)->queue($conversation, ['type' => 'text', 'text' => $data['message']], $request->user(), null);
    if ($created) {
        $this->afterAgentMessage($conversation, $message);
        \App\Events\MessageSent::dispatch(MessagePresenter::toArray($message));
    }

    return redirect()->route('chat.show', $conversation->id)->with('success', "Mensaje en cola por «{$account->name}».");
}
}