<?php

namespace App\Http\Controllers\Evolution;

use App\Http\Controllers\Controller;
use App\Models\EvolutionWebhookEvent;
use App\Models\PersonalAccount;
use App\Services\Evolution\EvolutionEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * Webhook de Evolution, separado del de Meta. Cada número tiene su propia URL
 * secreta (/webhook/evolution/{token}) y Evolution manda además el token en
 * la cabecera x-crm-token.
 */
class EvolutionWebhookController extends Controller
{
    public function __invoke(Request $request, string $token, EvolutionEvents $events)
    {
        $account = strlen($token) >= 32 ? PersonalAccount::where('webhook_token', $token)->first() : null;
        $header = $request->header('x-crm-token');
        if (! $account || ($header !== null && ! hash_equals($account->webhook_token, (string) $header))) {
            return response()->json(['error' => 'not found'], 404);
        }

        $event = (string) $request->json('event', '');
        $instance = $request->json('instance');
        if ($instance !== null && $instance !== $account->instance_name) {
            return response()->json(['ok' => true]); // aviso de otra instancia: se ignora
        }

        // El QR en base64 pesa y caduca en segundos: no se guarda en el registro.
        // Tampoco los archivos (fotos, audios): se guardan aparte.
        $payload = Arr::except($request->json()->all(), ['apikey', 'data.qrcode.base64', 'data.message.base64']);
        $log = EvolutionWebhookEvent::create(['personal_account_id' => $account->id, 'event' => mb_substr($event, 0, 60), 'payload' => $payload]);

        try {
            $events->apply($account, $event, $request->json('data'));
            $log->update(['processed_at' => now()]);
        } catch (\Throwable $e) {
            Log::warning('Aviso de Evolution no procesado: '.$e->getMessage());
            $log->update(['error' => mb_substr($e->getMessage(), 0, 500)]);
        }

        return response()->json(['ok' => true]);
    }
}
