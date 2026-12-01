<?php

namespace App\Http\Controllers;

use App\Models\InternalConversation;
use App\Models\InternalMessageRead;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

class InternalChatController extends Controller
{
    public function index(Request $request)
    {
        $authId = auth()->id();

        $users = User::where('id', '!=', $authId)
            ->orderBy('name')
            ->get()
            ->map(function ($user) use ($authId) {
                $conversation = InternalConversation::where('is_group', false)
                    ->whereHas('users', fn($q) => $q->where('user_id', $authId))
                    ->whereHas('users', fn($q) => $q->where('user_id', $user->id))
                    ->with(['messages' => fn($q) => $q->latest()->limit(1)])
                    ->first();

                $lastMessage = $conversation?->messages->first();
                $unreadCount = 0;
                if ($conversation) {
                    $lastRead = $conversation->reads()
                        ->where('user_id', $authId)
                        ->value('read_at');
                    $unreadCount = $conversation->messages()
                        ->where('sender_id', '!=', $authId)
                        ->when($lastRead, fn($q) => $q->where('created_at', '>', $lastRead))
                        ->count();
                }

                return [
                    'id'              => $user->id,
                    'name'            => $user->name,
                    'email'           => $user->email,
                    'rol'             => $user->rol?->nombre,
                    'conversation_id' => $conversation?->id,
                    'last_message'    => $lastMessage?->body ?? ($lastMessage?->attachment_path ? 'Archivo' : null),
                    'last_time'       => $lastMessage?->created_at->diffForHumans(),
                    'unread_count'    => $unreadCount,
                    'last_timestamp'  => $lastMessage?->created_at->timestamp,
                ];
            })
            ->sortByDesc('last_timestamp')
            ->values();

        return Inertia::render('InternalChat/Index', [
            'users' => $users,
        ]);
    }

    public function show($id)
    {
        $authId = auth()->id();
        $user = User::findOrFail($id);

        $conversation = InternalConversation::where('is_group', false)
            ->whereHas('users', fn($q) => $q->where('user_id', $authId))
            ->whereHas('users', fn($q) => $q->where('user_id', $user->id))
            ->first();

        if (!$conversation) {
            $conversation = InternalConversation::create(['is_group' => false]);
            $conversation->users()->sync([$authId, $user->id]);
        }

        // Registrar lectura
        InternalMessageRead::updateOrCreate(
            [
                'internal_conversation_id' => $conversation->id,
                'user_id'                  => $authId,
            ],
            ['read_at' => now()]
        );

        $conversation->load(['users', 'messages.sender']);
        $messages = $conversation->messages->map(fn($msg) => [
            'id'              => $msg->id,
            'body'            => $msg->body,
            'sender_id'       => $msg->sender_id,
            'sender_name'     => $msg->sender->name ?? 'Usuario',
            'time'            => $msg->created_at->format('H:i'),
            'attachment_url'  => \App\Support\MediaStore::url($msg->attachment_path),
            'mime_type'       => $msg->mime_type,
        ]);

        return Inertia::render('InternalChat/Show', [
            'conversation' => [
                'id'           => $conversation->id,
                'title'        => $user->name,
                'participants' => $conversation->users->pluck('name')->implode(', '),
            ],
            'messages' => $messages,
        ]);
    }

    public function store(Request $request, InternalConversation $conversation)
    {
        abort_unless(
            $conversation->users()->where('users.id', auth()->id())->exists(),
            403
        );

        $request->validate([
            'message'    => 'nullable|string',
            'attachment' => 'nullable|file|'.\App\Support\Uploads::MIMES.'|max:16384',
        ]);

        $attachmentPath = null;
        $mimeType = null;
        if ($request->hasFile('attachment')) {
            $file = $request->file('attachment');
            $attachmentPath = \App\Support\MediaStore::putUpload($file, \App\Support\MediaStore::APP, 'internal-chat');
            $mimeType = $file->getMimeType();
        }

        if (!$request->message && !$attachmentPath) {
            return back()->withErrors(['message' => 'Debe enviar un mensaje o un archivo.']);
        }

        $message = $conversation->messages()->create([
            'sender_id'       => auth()->id(),
            'body'            => $request->message ?? '',
            'attachment_path' => $attachmentPath,
            'mime_type'       => $mimeType,
        ]);

        event(new \App\Events\InternalMessageSent($message));
        $authId = auth()->id();
        $otherUserId = $conversation->users()->where('user_id', '!=', $authId)->first()->id;

        // Calcular contador de no leídos para el otro usuario
        $lastRead = \App\Models\InternalMessageRead::where('internal_conversation_id', $conversation->id)
            ->where('user_id', $otherUserId)
            ->value('read_at');
        $unreadCount = $conversation->messages()
            ->where('sender_id', '!=', $otherUserId)
            ->when($lastRead, fn($q) => $q->where('created_at', '>', $lastRead))
            ->count();

        event(new \App\Events\InternalConversationUpdated([
            'recipient_id'  => $otherUserId,
            // En la bandeja del destinatario la fila corresponde a quien envía.
            'user_id'       => $authId,
            'last_message'  => $message->body ?? ($message->attachment_path ? 'Archivo' : 'Sin mensajes'),
            'last_time'     => $message->created_at->diffForHumans(),
            'last_timestamp'=> $message->created_at->timestamp,
            'unread_count'  => $unreadCount,
        ]));
        return back()->with('success', 'Mensaje enviado.');
    }
}