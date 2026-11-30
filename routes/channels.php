<?php

use App\Models\InternalConversation;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
| Todos los canales son privados: el navegador debe tener sesión y el
| permiso correspondiente para poder escuchar.
*/

Broadcast::channel('App.Models.User.{id}', function (User $user, $id) {
    return (int) $user->id === (int) $id;
});

// Bandeja general de conversaciones de WhatsApp
Broadcast::channel('conversations', function (User $user) {
    return $user->can('chat');
});

// Mensajes de una conversación de WhatsApp
Broadcast::channel('conversation.{conversationId}', function (User $user, $conversationId) {
    return $user->can('chat');
});

// Bandeja del chat interno de cada usuario
Broadcast::channel('internal-inbox.{userId}', function (User $user, $userId) {
    return (int) $user->id === (int) $userId;
});

// Mensajes de una conversación interna: solo sus participantes
Broadcast::channel('internal-conversation.{conversationId}', function (User $user, $conversationId) {
    return InternalConversation::whereKey($conversationId)
        ->whereHas('users', fn ($q) => $q->where('users.id', $user->id))
        ->exists();
});
