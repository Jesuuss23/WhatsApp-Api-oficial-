<?php

namespace App\Support;

use App\Events\ConversationUpdated;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Str;

/**
 * Forma única de una conversación en la bandeja (carga inicial, paginación,
 * búsqueda y eventos en tiempo real).
 */
class ConversationPresenter
{
    public static function listItem(Conversation $conversation, ?Message $last = null): array
    {
        $conversation->loadMissing(['contact.tags', 'user', 'personalAccount']);
        $contact = $conversation->contact;
        $last ??= $conversation->relationLoaded('messages')
            ? $conversation->messages->first()
            : $conversation->messages()->latest('id')->first();

        return [
            'id' => $conversation->id,
            'contact_id' => $contact->id,
            'contact_name' => self::contactName($contact),
            'whatsapp_id' => $contact->whatsapp_id,
            'channel' => $contact->channel ?? 'whatsapp',
            'estado' => $conversation->estado,
            'asignado_a' => $conversation->user?->nombre,
            'asignado_id' => $conversation->user_id,
            'line_id' => $conversation->whatsapp_account_id,
            // Número personal (Evolution) por el que se atiende; null = línea oficial.
            'personal_line_id' => $conversation->personal_account_id,
            'personal_line' => $conversation->personalAccount?->name,
            'last_message' => $last ? self::preview($last) : null,
            'last_from' => $last ? ($last->direccion === 'incoming' ? 'contact' : 'agent') : null,
            'last_status' => $last && $last->direccion === 'outgoing' ? $last->estado : null,
            'last_at' => ($last?->created_at ?? $conversation->updated_at)?->toIso8601String(),
            'unread_count' => (int) $conversation->unread_count,
            // ¿Cuántos otros números (oficial o personales) tienen chat con este cliente?
            'other_lines' => (int) ($conversation->other_lines ?? \Illuminate\Support\Facades\DB::table('conversations')
                ->where('contact_id', $conversation->contact_id)
                ->whereRaw('coalesce(personal_account_id, 0) <> ?', [(int) $conversation->personal_account_id])
                ->distinct()->count(\Illuminate\Support\Facades\DB::raw('coalesce(personal_account_id, 0)'))),
            'ultimo_lector_id' => $conversation->ultimo_lector_id,
            'tags' => $contact->tags->map(fn ($t) => [
                'id' => $t->id,
                'nombre' => $t->nombre,
                'color_hex' => $t->color_hex,
            ])->values(),
        ];
    }

    /** Avisa a la bandeja de todos los usuarios que la conversación cambió. */
    public static function broadcast(Conversation $conversation, ?Message $last = null): void
    {
        $conversation->unsetRelation('messages');
        $conversation->load(['contact.tags', 'user']);

        ConversationUpdated::dispatch(self::listItem($conversation, $last));
    }

    public static function contactName($contact): string
    {
        // Un cliente que WhatsApp solo identifica con su id anónimo no tiene número que mostrar.
        $fallback = str_ends_with((string) $contact->whatsapp_id, '@lid') ? 'Número oculto por WhatsApp' : $contact->whatsapp_id;

        return $contact->nombre_personalizado ?: ($contact->nombre_whatsapp ?: $fallback);
    }

    public static function preview(Message $message): string
    {
        $labels = [
            'image' => 'Imagen', 'video' => 'Video', 'audio' => 'Audio', 'document' => 'Documento',
            'sticker' => 'Sticker', 'location' => 'Ubicación', 'template' => 'Plantilla',
            'interactive' => 'Mensaje con botones', 'contacts' => 'Contacto',
        ];
        $text = trim((string) $message->texto_cuerpo);

        if ($text === '') {
            $text = $labels[$message->tipo] ?? 'Mensaje';
        }

        return Str::limit(preg_replace('/\s+/', ' ', $text), 90);
    }
}
