<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\TelephonyAgent;
use App\Models\TelephonyNumber;
use App\Models\TelephonySetting;
use App\Services\Telephony\TelephonyException;
use App\Services\Telephony\TelephonyProviders;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Teléfono web de cada agente: token del proveedor, disponibilidad, datos de
 * quien llama y llamadas salientes. Requiere el permiso «calls» y el modo
 * «Contestar en el navegador».
 */
class PhoneController extends Controller
{
    public function token(Request $request)
    {
        $settings = $this->browserSettings();
        $agent = TelephonyAgent::for($request->user());

        try {
            $config = TelephonyProviders::make($settings)->webToken($agent);
        } catch (TelephonyException $e) {
            return response()->json(['message' => 'No se pudo preparar el teléfono web: '.$e->getMessage()], 422);
        }

        $agent->update(['last_seen_at' => now()]);

        return response()->json($config + [
            'provider' => $settings->provider,
            'available' => $agent->is_available,
        ]);
    }

    /** Disponible / no disponible, y latido para saber que el teléfono sigue abierto. */
    public function presence(Request $request)
    {
        $this->browserSettings();
        $data = $request->validate(['available' => ['nullable', 'boolean']]);
        $agent = TelephonyAgent::for($request->user());

        $agent->forceFill(array_filter([
            'is_available' => $data['available'] ?? null,
            'last_seen_at' => now(),
        ], fn ($v) => $v !== null))->save();

        return response()->json([
            'available' => $agent->is_available,
            'online' => TelephonyAgent::reachable()->count(),
        ]);
    }

    /** Quién llama: la llamada en curso de ese número, con su contacto y su chat. */
    public function lookup(Request $request)
    {
        $this->browserSettings();
        $from = (string) $request->validate(['from' => ['required', 'string', 'max:64']])['from'];
        $digits = preg_replace('/\D+/', '', $from);

        $call = Call::with('contact')
            ->where('outcome', 'in_progress')
            ->where('started_at', '>=', now()->subMinutes(10))
            ->where(fn ($q) => $q->where('from', $from)->when($digits !== '', fn ($w) => $w->orWhere('from', 'like', '%'.$digits)))
            ->latest('id')
            ->first();

        $contact = $call?->contact ?? ($digits !== '' ? Contact::where('whatsapp_id', $digits)->first() : null);

        return response()->json([
            'call_id' => $call?->id,
            'number' => $call?->from ?? $from,
            'name' => $contact ? ($contact->nombre_personalizado ?: $contact->nombre_whatsapp) : null,
            'contact_id' => $contact?->id,
            'conversation_id' => $contact ? $this->chatFor($request, $contact->id) : null,
            'city' => $call?->caller_city,
        ]);
    }

    /** El agente contestó en su navegador: queda como quien atendió. */
    public function answered(Request $request, Call $call)
    {
        $this->browserSettings();
        $call->forceFill([
            'user_id' => $request->user()->id,
            'answered_by' => $request->user()->nombre ?: $request->user()->name,
            'answered_at' => $call->answered_at ?? now(),
        ])->save();

        return response()->json(['ok' => true]);
    }

    /**
     * Llamar a un cliente: primero timbra el navegador del agente (se contesta
     * solo) y al contestar se marca al cliente desde un número conectado.
     */
    public function dial(Request $request)
    {
        $settings = $this->browserSettings();
        $data = $request->validate([
            'number' => ['required', 'string', 'max:32'],
            'contact_id' => ['nullable', 'integer', 'exists:contacts,id'],
            'line' => ['nullable', 'integer'],
        ]);

        $to = $this->e164($data['number']);
        if (! $to) {
            return response()->json(['message' => 'Escribe el número con código de país, por ejemplo +51987654321.'], 422);
        }

        $line = TelephonyNumber::where('is_active', true)
            ->when($data['line'] ?? null, fn ($q, $id) => $q->where('id', $id))
            ->orderBy('id')->first();
        if (! $line) {
            return response()->json(['message' => 'No hay ningún número conectado para llamar.'], 422);
        }

        $agent = TelephonyAgent::for($request->user());
        $contactId = $data['contact_id'] ?? Contact::where('whatsapp_id', ltrim($to, '+'))->value('id');

        $call = Call::create([
            'provider' => $settings->provider,
            'provider_sid' => 'pendiente-'.Str::uuid(),
            'telephony_number_id' => $line->id,
            'contact_id' => $contactId,
            'user_id' => $request->user()->id,
            'answered_by' => $request->user()->nombre ?: $request->user()->name,
            'direction' => 'outbound',
            'from' => $line->phone_number,
            'to' => $to,
            'status' => 'queued',
            'outcome' => 'in_progress',
            'started_at' => now(),
        ]);

        try {
            $sid = TelephonyProviders::make($settings)->startOutbound($agent, $line->phone_number, [
                'answer' => route('webhooks.voice.bridge', ['token' => $settings->webhook_token, 'call' => $call->id]),
                'status' => route('webhooks.voice.status', $settings->webhook_token),
            ]);
        } catch (TelephonyException $e) {
            $call->update(['status' => 'failed', 'outcome' => 'failed', 'ended_at' => now()]);

            return response()->json(['message' => 'No se pudo iniciar la llamada: '.$e->getMessage()], 422);
        }

        $call->update(['provider_sid' => mb_substr($sid, 0, 128)]);

        return response()->json(['call_id' => $call->id, 'from' => $line->phone_number, 'to' => $to]);
    }

    private function browserSettings(): TelephonySetting
    {
        $settings = TelephonySetting::current();
        abort_unless($settings->answersInBrowser(), 404, 'El teléfono web no está activo.');

        return $settings;
    }

    private function e164(string $number): ?string
    {
        $clean = preg_replace('/[^\d+]/', '', $number);
        if (! str_starts_with($clean, '+')) {
            // Números de WhatsApp: vienen con código de país pero sin «+».
            $clean = '+'.$clean;
        }

        return preg_match('/^\+[1-9]\d{6,14}$/', $clean) ? $clean : null;
    }

    private function chatFor(Request $request, int $contactId): ?int
    {
        if (! $request->user()->can('chat')) {
            return null;
        }

        return Conversation::visibleTo($request->user())
            ->where('contact_id', $contactId)
            ->whereNull('personal_account_id')
            ->latest('id')
            ->value('id');
    }
}
