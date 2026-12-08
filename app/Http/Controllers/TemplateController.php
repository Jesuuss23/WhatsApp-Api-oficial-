<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\WhatsAppAccount;
use App\Services\WhatsApp\WhatsAppConfig;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;

class TemplateController extends Controller
{

    /**
     * Plantillas aprobadas de la línea elegida (?line=id) o de la línea del chat
     * (?conversation=id). Las plantillas son de cada cuenta de WhatsApp Business:
     * un número de otra cuenta no muestra las de la principal.
     */
    public function index(Request $request)
    {
        $account = null;
        if ($request->filled('conversation')) {
            $conversation = Conversation::find((int) $request->query('conversation'));
            abort_if($conversation && ! $conversation->isVisibleTo($request->user()), 404);
            $account = $conversation?->whatsappAccount;
        } elseif ($request->filled('line')) {
            $account = WhatsAppAccount::where('is_active', true)->find((int) $request->query('line'));
        }

        try {
            $ws = new WhatsAppService(WhatsAppConfig::forAccount($account));
            if ($account && ! self::inSameBusinessAccount($account, $ws)) {
                return response()->json(['error' => "«{$account->name}» está en otra cuenta de WhatsApp Business: escribe su WhatsApp Business Account ID en Configuración → WhatsApp para ver sus plantillas."], 422);
            }

            $templates = collect($ws->getTemplates())
                ->map(fn ($t) => (array) $t)
                ->filter(fn ($t) => strtoupper((string) ($t['status'] ?? 'APPROVED')) === 'APPROVED')
                ->map(fn ($t) => [
                    'id'         => $t['id'] ?? $t['name'],
                    'name'       => $t['name'],
                    'language'   => $t['language'] ?? 'es',
                    'category'   => $t['category'] ?? 'UTILITY',
                    'components' => $t['components'] ?? [],
                ])->values();

            return response()->json($templates);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Una línea sin su propio WhatsApp Business Account ID usa el de la principal.
     * Eso solo vale si el número de verdad está en esa cuenta: se pregunta a Meta
     * qué números tiene (queda en caché unos minutos).
     */
    public static function inSameBusinessAccount(WhatsAppAccount $account, WhatsAppService $ws): bool
    {
        if ($account->is_default || filled($account->business_account_id)) {
            return true;
        }
        $waba = (string) $ws->config()->businessAccountId;
        $numbers = \Illuminate\Support\Facades\Cache::remember('waba-phones:'.$waba, now()->addMinutes(10), fn () => $ws->phoneNumberIds());

        return in_array((string) $account->phone_number_id, $numbers, true);
    }

    public function send(Request $request, $conversationId, WhatsAppService $ws)
    {
        $conversation = Conversation::findOrFail($conversationId);
        $contact = $conversation->contact;
        if ($contact->isGroup() && ! $contact->group?->isLive()) {
            return response()->json(['error' => 'Este grupo ya no existe en WhatsApp.'], 422);
        }
        // En un grupo el destino es el id del grupo.
        $to = $contact->isGroup() ? $contact->channelUserId() : $contact->whatsapp_id;
        $ws = WhatsAppService::forConversation($conversation); // por la línea del chat

        $request->validate([
            'template_name' => 'required|string',
            'language'      => 'required|string|max:10',
            'parameters'    => 'nullable|array',
        ]);

        try {
            $result = $ws->sendTemplate(
                $to,
                $request->template_name,
                $request->language,
                $request->parameters ?? [],
                null,
                $contact->isGroup() ? 'group' : 'individual',
            );

            // Obtener el contenido real de la plantilla
            $templateData = $ws->getTemplateByNameAndLanguage($request->template_name, $request->language);
            $realText = '';
            if ($templateData) {
                $bodyComponent = collect($templateData['components'] ?? [])->firstWhere('type', 'BODY');
                if ($bodyComponent && isset($bodyComponent['text'])) {
                    $realText = $bodyComponent['text'];
                    foreach (($request->parameters ?? []) as $i => $param) {
                        $realText = str_replace('{{' . ($i + 1) . '}}', $param, $realText);
                    }
                }
            }
            if (empty($realText)) {
                $realText = 'Template: ' . $request->template_name;
            }

            $message = \App\Models\Message::create([
                'conversation_id' => $conversation->id,
                'contact_id'      => $conversation->contact_id,
                'user_id'         => auth()->id(),
                'meta_message_id' => $result['messages'][0]['id'] ?? null,
                'whatsapp_account_id' => $ws->config()->account?->id,
                'direccion'       => 'outgoing',
                'tipo'            => 'text',
                'estado'          => 'sent',
                'texto_cuerpo'    => $realText,
            ]);

            $messageData = [
                'id'               => $message->id,
                'conversation_id'  => $message->conversation_id,
                'texto_cuerpo'     => $message->texto_cuerpo,
                'tipo'             => $message->tipo,
                'direccion'        => $message->direccion,
                'created_at'       => $message->created_at,
                'attachment'       => null,
                'location'         => null,
                'reply_to'         => null,
                'urls'             => [],
            ];
            \App\Events\MessageSent::dispatch($messageData);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}