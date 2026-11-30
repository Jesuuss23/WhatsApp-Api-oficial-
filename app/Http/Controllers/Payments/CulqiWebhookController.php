<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessCulqiEventJob;
use App\Models\CulqiEvent;
use App\Models\CulqiSetting;
use Illuminate\Http\Request;

/**
 * Recibe los eventos de Culqi. El cuerpo nunca se da por cierto: el trabajo en
 * cola vuelve a consultar el cargo u orden en la API de Culqi antes de actuar.
 */
class CulqiWebhookController extends Controller
{
    public function __invoke(Request $request, string $token)
    {
        $settings = CulqiSetting::current();

        if (! hash_equals($settings->webhook_token, $token)) {
            abort(404);
        }

        $payload = $request->json()->all();
        if (! is_array($payload) || $payload === []) {
            return response()->json(['ok' => false], 400);
        }

        $event = CulqiEvent::create([
            'event_id' => is_string($payload['id'] ?? null) ? mb_substr($payload['id'], 0, 191) : null,
            'type' => is_string($payload['type'] ?? null) ? mb_substr($payload['type'], 0, 191) : null,
            'payload' => $payload,
        ]);

        $settings->forceFill(['last_webhook_at' => now()])->saveQuietly();

        ProcessCulqiEventJob::dispatch($event->id);

        return response()->json(['ok' => true]);
    }
}
