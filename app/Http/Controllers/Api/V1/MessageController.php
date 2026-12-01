<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Ai\BotMessenger;
use App\Services\Flows\NodeExecutor;
use App\Support\Api\ApiPresenter;
use App\Support\Api\JsonSchema;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Envía un mensaje de WhatsApp por el mismo camino que el panel (cola,
 * reintentos y estados). Con «Idempotency-Key» el mismo pedido repetido no
 * envía dos veces.
 */
class MessageController extends Controller
{
    public function store(Request $request, BotMessenger $messenger)
    {
        JsonSchema::validate('message.send', $request->all());

        $key = $request->header('Idempotency-Key');
        $cacheKey = $key ? 'api-idem:'.$request->user()->id.':'.hash('sha256', $key) : null;
        if ($cacheKey && ($previous = Cache::get($cacheKey)) && ($message = Message::find($previous))) {
            return response()->json(['data' => ApiPresenter::message($message), 'idempotent_replay' => true], 202);
        }

        $phone = ltrim($request->input('to'), '+');
        $contact = Contact::firstOrCreate(['whatsapp_id' => $phone], ['channel' => 'whatsapp']);
        if (! $contact->isWhatsApp()) {
            return response()->json(['message' => 'Ese número no es un contacto de WhatsApp.'], 422);
        }
        $conversation = Conversation::where('contact_id', $contact->id)->where('estado', '!=', 'cerrada')->latest('id')->first()
            ?? Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);

        if ($request->input('type') === 'text') {
            if (! NodeExecutor::windowOpen($conversation)) {
                return response()->json(['message' => 'Pasaron más de 24 h desde el último mensaje del cliente: WhatsApp solo permite enviar una plantilla (type=template).'], 422);
            }
            $message = $messenger->text($conversation, $request->input('text'), 'api');
        } else {
            $template = $request->input('template');
            $message = $messenger->send($conversation, [
                'type' => 'template',
                'text' => "Plantilla: {$template['name']}",
                'template' => ['name' => $template['name'], 'language' => $template['language'] ?? 'es', 'params' => array_values($template['params'] ?? [])],
            ], 'api');
        }

        if ($cacheKey) {
            Cache::put($cacheKey, $message->id, now()->addDay());
        }
        Audit::log('api.message_sent', $message, ['client' => $request->user()->name, 'type' => $request->input('type')]);

        return response()->json(['data' => ApiPresenter::message($message->fresh())], 202);
    }
}
