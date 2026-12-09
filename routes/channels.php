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
    $conversation = \App\Models\Conversation::find((int) $conversationId);

    return $user->can('chat') && (! $conversation || $conversation->isVisibleTo($user));
});

// Bandeja de un número personal (Evolution): solo quienes lo tienen asignado
Broadcast::channel('conversations.personal.{accountId}', function (User $user, $accountId) {
    $account = \App\Models\PersonalAccount::find((int) $accountId);

    return $user->can('chat') && $account && $account->canUse($user);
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

// Sala de una auditoría: supervisores y operadores invitados
Broadcast::channel('audit.{auditId}', function (User $user, $auditId) {
    $audit = \App\Models\Audit::find((int) $auditId);

    return $audit && $audit->canJoin($user);
});
