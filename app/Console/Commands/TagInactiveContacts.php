<?php

namespace App\Console\Commands;

use App\Models\Conversation;
use App\Models\Tag;
use Illuminate\Console\Command;

class TagInactiveContacts extends Command
{
    protected $signature = 'tags:inactive-contacts';
    protected $description = 'Asigna la etiqueta "24H" a contactos sin actividad en las últimas 24 horas';

    public function handle()
    {
        $tag24 = Tag::firstOrCreate(
            ['nombre' => '24H'],
            ['color_hex' => '#FFA500']
        );

        // Obtener conversaciones no cerradas cuyo último mensaje tenga más de 24 horas
        // Solo la línea oficial: la etiqueta 24H es por su ventana de 24 horas.
        $conversations = Conversation::where('estado', '!=', 'cerrada')->whereNull('personal_account_id')
            ->whereHas('messages', function ($query) {
                $query->where('created_at', '<', now()->subDay());
            })
            ->with('contact.tags')
            ->get();

        foreach ($conversations as $conversation) {
            $lastMessage = $conversation->messages()->latest()->first();
            if ($lastMessage && $lastMessage->created_at->diffInHours(now()) >= 24) {
                // Asignar etiqueta si no la tiene
                $conversation->contact->tags()->syncWithoutDetaching([$tag24->id]);
            }
        }

        $this->info('Etiquetas 24H actualizadas correctamente.');
    }
}