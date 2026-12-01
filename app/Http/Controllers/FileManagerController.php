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
                    'url'             => \App\Support\MediaStore::url($attachment->ruta_archivo),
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
            $attachment->delete();
            // Solo se borra del almacenamiento si ningún otro mensaje usa el mismo archivo.
            \App\Support\MediaStore::release($attachment->ruta_archivo);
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

        $attachment = \App\Models\MessageAttachment::with('message.attachments')->findOrFail($request->attachment_id);
        $data = $attachment->message ? \App\Http\Controllers\ChatController::forwardPayload($attachment->message) : null;
        if (! $data || empty($data['media_path'])) {
            return response()->json(['message' => 'Este archivo no se puede enviar.'], 422);
        }
        // Siempre el archivo elegido (un mensaje podría tener más de uno), sin copiarlo.
        $data = ['media_path' => $attachment->ruta_archivo, 'mime_type' => $attachment->mime_type, 'filename' => $attachment->nombre_original ?: basename($attachment->ruta_archivo)] + $data;
        $outbound = app(\App\Services\WhatsApp\OutboundMessageService::class);

        foreach (\App\Models\Contact::whereIn('id', $request->contact_ids)->get() as $contact) {
            if (! $contact->isWhatsApp()) {
                continue; // los archivos se envían solo por WhatsApp
            }
            $targetConversation = \App\Models\Conversation::where('contact_id', $contact->id)->where('estado', '!=', 'cerrada')->first()
                ?? \App\Models\Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);

            [$message, $created] = $outbound->queue($targetConversation, $data, $request->user());
            if ($created) {
                \App\Events\MessageSent::dispatch(\App\Support\MessagePresenter::toArray($message));
                \App\Support\ConversationPresenter::broadcast($targetConversation, $message);
            }
        }

        return response()->json(['success' => true]);
    }
}