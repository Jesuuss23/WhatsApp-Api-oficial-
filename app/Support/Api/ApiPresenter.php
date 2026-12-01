<?php

namespace App\Support\Api;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Services\Orders\OrderSync;

/**
 * Forma pública (estable) de los datos en la API y en los webhooks: nombres
 * en inglés y sin columnas internas.
 */
class ApiPresenter
{
    public static function contact(Contact $c): array
    {
        return [
            'id' => $c->id,
            'phone' => $c->whatsapp_id,
            'channel' => $c->channel ?? 'whatsapp',
            'name' => $c->nombre_personalizado ?: $c->nombre_whatsapp,
            'whatsapp_name' => $c->nombre_whatsapp,
            'tags' => $c->relationLoaded('tags') ? $c->tags->pluck('nombre')->filter()->values()->all() : null,
            'marketing_opt_out' => $c->marketing_opt_out_at !== null,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }

    public static function conversation(Conversation $c): array
    {
        return [
            'id' => $c->id,
            'contact_id' => $c->contact_id,
            'status' => $c->estado,
            'assigned_user_id' => $c->user_id,
            'opened_at' => ($c->abierta_at ?? $c->created_at)?->toIso8601String(),
            'closed_at' => $c->cerrada_at?->toIso8601String(),
            'updated_at' => $c->updated_at?->toIso8601String(),
            'contact' => $c->relationLoaded('contact') && $c->contact ? self::contact($c->contact) : null,
        ];
    }

    public static function message(Message $m): array
    {
        return [
            'id' => $m->id,
            'conversation_id' => $m->conversation_id,
            'contact_id' => $m->contact_id,
            'direction' => $m->direccion === 'incoming' ? 'in' : 'out',
            'origin' => $m->origin,
            'type' => $m->tipo,
            'text' => $m->texto_cuerpo,
            'status' => $m->estado,
            'whatsapp_id' => $m->meta_message_id,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }

    public static function order(Order $o): array
    {
        return OrderSync::payload($o, 'api', '')['order'] + ['updated_at' => $o->updated_at?->toIso8601String()];
    }
}
