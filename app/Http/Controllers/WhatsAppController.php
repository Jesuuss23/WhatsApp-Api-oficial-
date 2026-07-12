<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\WebhookService;
class WhatsAppController extends Controller
{
    public function verifyWebhook(Request $request)
    {
        $webhookVerifyToken = 'DonguandoMetaSecret2026_'; 

        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        if ($mode && $token) {
            if ($mode === 'subscribe' && $token === $webhookVerifyToken) {
                return response($challenge, 200)->header('Content-Type', 'text/plain');
            }
        }

        return response('No autorizado', 403);
    }

    public function receiveMessage(Request $request)
    {
        (new WebhookService())->process($request->all());
        return response('EVENT_RECEIVED', 200);
    }
}