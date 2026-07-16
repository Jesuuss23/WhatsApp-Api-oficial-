<?php

namespace App\Http\Controllers;

use App\Models\MessageAttachment;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Storage;

class FileManagerController extends Controller
{
    /**
     * Página principal de archivos.
     */
    public function index(Request $request)
    {
        $tipo = $request->query('tipo', 'image');
        $search = $request->query('search');
        $fecha = $request->query('fecha');

        $query = MessageAttachment::whereHas('message', function ($q) use ($tipo) {
            if ($tipo !== 'all') {
                $q->where('tipo', $tipo);
            }
        });

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('nombre_original', 'like', "%{$search}%")
                ->orWhere('ruta_archivo', 'like', "%{$search}%");
            });
        }

        if ($fecha) {
            $query->whereHas('message', function ($q) use ($fecha) {
                $q->whereDate('created_at', $fecha);
            });
        }

        $files = $query->with('message.contact')
            ->orderByDesc('message_attachments.id')
            ->limit(200)
            ->get()
            ->map(function ($attachment) {
                return [
                    'id'              => $attachment->id,
                    'url'             => asset('storage/' . $attachment->ruta_archivo),
                    'nombre_original' => $attachment->nombre_original ?? basename($attachment->ruta_archivo),
                    'mime_type'       => $attachment->mime_type,
                    'tamano_bytes'    => $attachment->tamano_bytes,
                    'tipo'            => $attachment->message->tipo ?? 'image',
                    'fecha'           => optional($attachment->message)->created_at?->format('Y-m-d') ?? 'Sin fecha',
                    'conversation_id' => $attachment->message->conversation_id ?? null,
                    'contact_name'    => optional($attachment->message->contact)->nombre_whatsapp ?? 'Desconocido',
                ];
            });

        return Inertia::render('Files/Index', [
            'files'   => $files,
            'filters' => [
                'tipo'   => $tipo,
                'search' => $search ?? '',
                'fecha'  => $fecha ?? '',
            ],
        ]);
    }

    /**
     * Eliminar uno o varios archivos (solicitud AJAX).
     */
    public function destroy(Request $request)
    {
        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:message_attachments,id',
        ]);

        $attachments = MessageAttachment::whereIn('id', $request->ids)->get();

        foreach ($attachments as $attachment) {
            Storage::disk('public')->delete($attachment->ruta_archivo);
            $attachment->delete();
        }

        return response()->json(['success' => true]);
    }
    public function sendToChats(Request $request)
    {
        $request->validate([
            'attachment_id' => 'required|integer|exists:message_attachments,id',
            'contact_ids'   => 'required|array|min:1',
            'contact_ids.*' => 'integer|exists:contacts,id',
        ]);

        $attachment = \App\Models\MessageAttachment::with('message')->findOrFail($request->attachment_id);
        $message = $attachment->message;
        $fileUrl = asset('storage/' . $attachment->ruta_archivo);

        $whatsappService = new \App\Services\WhatsAppService();
        $contacts = \App\Models\Contact::whereIn('id', $request->contact_ids)->get();

        foreach ($contacts as $contact) {
            $targetConversation = \App\Models\Conversation::where('contact_id', $contact->id)
                ->where('estado', '!=', 'cerrada')
                ->first();
            if (!$targetConversation) {
                $targetConversation = \App\Models\Conversation::create([
                    'contact_id' => $contact->id,
                    'estado'     => 'bot',
                ]);
            }

            try {
                switch ($message->tipo) {
                    case 'image':
                    case 'sticker':
                        $result = $whatsappService->sendImage($contact->whatsapp_id, $fileUrl, $message->texto_cuerpo);
                        break;
                    case 'video':
                        $result = $whatsappService->sendVideo($contact->whatsapp_id, $fileUrl, $message->texto_cuerpo);
                        break;
                    case 'audio':
                        $result = $whatsappService->sendAudio($contact->whatsapp_id, $fileUrl);
                        break;
                    case 'document':
                        $result = $whatsappService->sendDocument($contact->whatsapp_id, $fileUrl, $attachment->nombre_original);
                        break;
                    default:
                        continue 2;
                }

                $metaMessageId = $result['messages'][0]['id'] ?? null;

                $newMessage = \App\Models\Message::create([
                    'conversation_id' => $targetConversation->id,
                    'contact_id'      => $contact->id,
                    'user_id'         => auth()->id(),
                    'meta_message_id' => $metaMessageId,
                    'direccion'       => 'outgoing',
                    'tipo'            => $message->tipo,
                    'estado'          => 'sent',
                    'texto_cuerpo'    => $message->texto_cuerpo,
                ]);

                \App\Models\MessageAttachment::create([
                    'message_id'      => $newMessage->id,
                    'meta_media_id'   => $attachment->meta_media_id,
                    'ruta_archivo'    => $attachment->ruta_archivo,
                    'nombre_original' => $attachment->nombre_original,
                    'mime_type'       => $attachment->mime_type,
                    'tamano_bytes'    => $attachment->tamano_bytes,
                ]);

                $newMessage->load('attachments');
                \App\Events\MessageSent::dispatch($newMessage->toArray());

                $targetConversation->touch();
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
                \Log::error('Error enviando archivo a chat', ['contact_id' => $contact->id, 'error' => $e->getMessage()]);
            }
        }

        return response()->json(['success' => true]);
    }
}