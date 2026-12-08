<?php

namespace App\Services\Telephony;

use App\Jobs\FetchCallPriceJob;
use App\Models\Call;
use App\Models\Contact;
use App\Models\TelephonyNumber;

/** Registra en la tabla `calls` lo que Twilio va avisando de cada llamada. */
class CallLogger
{
    /** Llamada que acaba de entrar a uno de los números conectados. */
    public function incoming(array $p, string $provider = 'twilio'): Call
    {
        $call = Call::firstOrNew(['provider_sid' => mb_substr((string) $p['CallSid'], 0, 128)]);

        if (! $call->exists) {
            $call->fill([
                'provider' => $provider,
                'provider_account_sid' => filled($p['AccountSid'] ?? null) ? mb_substr((string) $p['AccountSid'], 0, 64) : null,
                'direction' => 'inbound',
                'from' => mb_substr((string) ($p['From'] ?? ''), 0, 64),
                'to' => mb_substr((string) ($p['To'] ?? ''), 0, 64),
                'status' => $p['CallStatus'] ?? 'ringing',
                'outcome' => 'in_progress',
                'caller_city' => filled($p['FromCity'] ?? null) ? mb_substr($p['FromCity'], 0, 191) : null,
                'caller_country' => filled($p['FromCountry'] ?? null) ? mb_substr($p['FromCountry'], 0, 8) : null,
                'started_at' => now(),
            ]);
            $call->telephony_number_id = TelephonyNumber::where('phone_number', $call->to)->value('id');
            $call->contact_id = $this->contactFor($call->from)?->id;
            $call->save();
        }

        return $call;
    }

    /** Resultado del desvío (<Dial>): si alguien contestó y cuánto hablaron. */
    public function dialed(Call $call, array $p): Call
    {
        $status = (string) ($p['DialCallStatus'] ?? '');
        $talk = (int) ($p['DialCallDuration'] ?? 0);

        if ($status === 'completed') {
            $call->fill([
                'outcome' => 'answered',
                'talk_seconds' => $talk,
                'answered_at' => $call->answered_at ?? now()->subSeconds($talk),
            ]);
        } else {
            $call->outcome = $status === 'busy' ? 'busy' : ($status === 'failed' ? 'failed' : 'missed');
        }
        $call->save();

        return $call;
    }

    /** Aviso de estado del número (StatusCallback): duración y fin de la llamada. */
    public function status(Call $call, array $p): Call
    {
        $status = (string) ($p['CallStatus'] ?? $call->status);
        $call->status = mb_substr($status, 0, 20);

        if (isset($p['CallDuration'])) {
            $call->duration = (int) $p['CallDuration'];
        }

        if ($call->isFinished()) {
            $call->ended_at ??= now();
            if ($call->outcome === 'in_progress') {
                $call->outcome = match ($status) {
                    'busy' => 'busy',
                    'failed' => 'failed',
                    default => 'missed',
                };
            }
        }
        $call->save();

        if (blank($call->provider_account_sid) && filled($p['AccountSid'] ?? null)) {
            $call->provider_account_sid = mb_substr((string) $p['AccountSid'], 0, 64);
            $call->save();
        }

        if ($call->isFinished() && $call->price === null) {
            FetchCallPriceJob::dispatch($call->id)->delay(now()->addSeconds(90));
        }

        return $call;
    }

    /** Busca al cliente por su número (los contactos de WhatsApp guardan solo dígitos). */
    public function contactFor(string $number): ?Contact
    {
        $digits = preg_replace('/\D+/', '', $number);
        if (strlen($digits) < 7) {
            return null;
        }

        return Contact::where('whatsapp_id', $digits)->first();
    }
}
