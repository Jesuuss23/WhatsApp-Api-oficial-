<?php

namespace App\Http\Middleware;

use App\Models\Conversation;
use App\Models\Message;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los chats de un número personal (Evolution) solo los abren los usuarios que
 * tienen ese número asignado. Se aplica a las rutas del chat con {id},
 * {conversation} o {message}.
 */
class EnsureConversationVisible
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $conversation = null;

        foreach (['id', 'conversation'] as $param) {
            if ($route?->hasParameter($param)) {
                $value = $route->parameter($param);
                $conversation = $value instanceof Conversation ? $value : Conversation::find((int) $value);
                break;
            }
        }
        if (! $conversation && $route?->hasParameter('message')) {
            $value = $route->parameter('message');
            $message = $value instanceof Message ? $value : Message::find((int) $value);
            $conversation = $message?->conversation;
        }

        if ($conversation && $request->user() && ! $conversation->isVisibleTo($request->user())) {
            abort(404);
        }

        return $next($request);
    }
}
