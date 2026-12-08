<?php

namespace Tests\Feature\Telephony;

use App\Jobs\DownloadCallRecordingJob;
use App\Models\Call;
use App\Models\TelephonyAgent;
use App\Models\TelephonySetting;
use App\Models\User;
use App\Services\Telephony\TwilioClient;
use App\Support\MediaStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class QueueHoursVoicemailTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-secreto-de-twilio-123456';

    private function configure(array $overrides = []): TelephonySetting
    {
        TelephonySetting::current()->update(array_merge([
            'is_enabled' => true,
            'provider' => 'twilio',
            'account_sid' => 'AC'.str_repeat('f0', 16),
            'auth_token' => self::TOKEN,
            'inbound_mode' => 'browser',
            'forward_to' => null,
            'ring_seconds' => 20,
        ], $overrides));

        return TelephonySetting::current();
    }

    private function twilio(string $name, array $params, array $query = [])
    {
        $url = route($name, ['token' => TelephonySetting::current()->webhook_token] + $query);

        return $this->post($url, $params, ['X-Twilio-Signature' => TwilioClient::signature(self::TOKEN, $url, $params)]);
    }

    private function ring(string $sid = 'CA1')
    {
        return $this->twilio('webhooks.voice', ['CallSid' => $sid, 'From' => '+51911111111', 'To' => '+15550001111', 'CallStatus' => 'ringing']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_business_hours_follow_lima_time(): void
    {
        $s = $this->configure(['business_hours_enabled' => true, 'business_hours' => TelephonySetting::DEFAULT_HOURS]);

        // Martes 10:00 en Lima (15:00 UTC): abierto. Martes 19:00: cerrado. Domingo: cerrado.
        $this->assertTrue($s->isOpen(Carbon::parse('2026-12-08 15:00:00', 'UTC')));
        $this->assertFalse($s->isOpen(Carbon::parse('2026-12-09 00:00:00', 'UTC')));
        $this->assertFalse($s->isOpen(Carbon::parse('2026-12-13 15:00:00', 'UTC')));
        // Sábado 12:30 abierto, 13:00 ya cerrado.
        $this->assertTrue($s->isOpen(Carbon::parse('2026-12-12 17:30:00', 'UTC')));
        $this->assertFalse($s->isOpen(Carbon::parse('2026-12-12 18:00:00', 'UTC')));
    }

    public function test_after_hours_calls_hear_the_message_and_can_leave_a_voicemail(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 15:00:00', 'UTC')); // domingo
        $this->configure(['business_hours_enabled' => true, 'business_hours' => TelephonySetting::DEFAULT_HOURS, 'voicemail_enabled' => true]);
        $agent = User::factory()->role('Asesor')->create();
        TelephonyAgent::for($agent)->update(['is_available' => true, 'last_seen_at' => now()]);

        $xml = $this->ring()->assertOk()->getContent();

        $this->assertStringContainsString(TelephonySetting::DEFAULT_AFTER_HOURS, $xml);
        $this->assertStringContainsString(TelephonySetting::DEFAULT_VOICEMAIL, $xml);
        $this->assertStringContainsString('<Record action="'.route('webhooks.voice.voicemail', TelephonySetting::current()->webhook_token).'"', $xml);
        $this->assertStringNotContainsString('<Client>', $xml);
    }

    public function test_without_free_agents_the_caller_waits_in_the_queue_with_music(): void
    {
        $this->configure(['queue_enabled' => true, 'queue_max_wait' => 120, 'hold_message' => 'Espera un momento, por favor.']);

        $xml = $this->ring()->assertOk()->getContent();

        $this->assertStringContainsString('<Say language="es-MX">Espera un momento, por favor.</Say>', $xml);
        $this->assertStringContainsString('<Play loop="1">'.TelephonySetting::DEFAULT_HOLD_MUSIC.'</Play>', $xml);
        $this->assertStringContainsString('<Redirect method="POST">'.route('webhooks.voice.queue', TelephonySetting::current()->webhook_token).'</Redirect>', $xml);
    }

    public function test_the_queue_rings_an_agent_as_soon_as_one_is_available(): void
    {
        $this->configure(['queue_enabled' => true]);
        $this->ring();

        $agent = User::factory()->role('Asesor')->create();
        TelephonyAgent::for($agent)->update(['is_available' => true, 'last_seen_at' => now()]);

        $xml = $this->twilio('webhooks.voice.queue', ['CallSid' => 'CA1'])->assertOk()->getContent();
        $this->assertStringContainsString('<Client>agent_'.$agent->id.'</Client>', $xml);
    }

    public function test_unanswered_agents_send_the_caller_back_to_the_queue_until_the_max_wait(): void
    {
        $this->configure(['queue_enabled' => true, 'queue_max_wait' => 60, 'voicemail_enabled' => true]);
        $agent = User::factory()->role('Asesor')->create();
        TelephonyAgent::for($agent)->update(['is_available' => true, 'last_seen_at' => now()]);
        $this->ring();

        $xml = $this->twilio('webhooks.voice.dial', ['CallSid' => 'CA1', 'DialCallStatus' => 'no-answer'], ['stage' => 'agents'])->getContent();
        $this->assertStringContainsString('<Redirect', $xml);

        // Pasada la espera máxima: buzón de voz.
        Call::where('provider_sid', 'CA1')->update(['started_at' => now()->subMinutes(2)]);
        $xml = $this->twilio('webhooks.voice.dial', ['CallSid' => 'CA1', 'DialCallStatus' => 'no-answer'], ['stage' => 'agents'])->getContent();
        $this->assertStringNotContainsString('<Redirect', $xml);
        $this->assertStringContainsString('<Record', $xml);
    }

    public function test_a_voicemail_is_saved_and_downloaded_to_our_storage(): void
    {
        Queue::fake();
        $this->configure(['voicemail_enabled' => true]);
        $this->ring();

        $this->twilio('webhooks.voice.voicemail', [
            'CallSid' => 'CA1', 'RecordingSid' => 'RE1', 'RecordingDuration' => '14',
            'RecordingUrl' => 'https://api.twilio.com/2010-04-01/Accounts/AC1/Recordings/RE1',
        ])->assertOk()->assertSee('Gracias, recibimos tu mensaje.', false);

        $call = Call::firstOrFail();
        $this->assertSame('voicemail', $call->outcome);
        $this->assertSame(14, $call->voicemail_duration);
        Queue::assertPushed(DownloadCallRecordingJob::class);

        // La descarga usa las credenciales del cliente y queda en nuestro almacenamiento.
        Storage::fake('public');
        Http::fake(['api.twilio.com/*/Recordings/RE1.mp3' => Http::response('ID3-audio-falso', 200, ['Content-Type' => 'audio/mpeg'])]);
        (new DownloadCallRecordingJob($call->id))->handle();

        $call->refresh();
        $this->assertNotNull($call->voicemail_path);
        $this->assertStringEndsWith('.mp3', $call->voicemail_path);
        $this->assertSame('ID3-audio-falso', MediaStore::get($call->voicemail_path));
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization'));

        // En «Llamadas» se puede escuchar.
        $this->actingAs(User::factory()->administrator()->create())->get(route('calls.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('calls.data.0.outcome', 'voicemail')
                ->where('calls.data.0.voicemail', MediaStore::url($call->voicemail_path))
                ->where('stats.voicemail_today', 1));
    }

    public function test_a_silent_or_missing_recording_does_not_count_as_voicemail(): void
    {
        $this->configure(['voicemail_enabled' => true]);
        $this->ring();

        $this->twilio('webhooks.voice.voicemail', ['CallSid' => 'CA1', 'RecordingDuration' => '0', 'RecordingUrl' => 'https://api.twilio.com/x']);

        $this->assertNotSame('voicemail', Call::firstOrFail()->outcome);
    }

    public function test_hours_queue_and_voicemail_are_saved_from_settings(): void
    {
        $this->configure();
        $hours = TelephonySetting::DEFAULT_HOURS;
        $hours['7'] = [['open' => '10:00', 'close' => '12:00']];

        $this->actingAs(User::factory()->admin()->create())->put(route('settings.telephony.update'), [
            'is_enabled' => true, 'provider' => 'twilio', 'inbound_mode' => 'browser', 'ring_seconds' => 20,
            'business_hours_enabled' => true, 'business_hours' => $hours,
            'queue_enabled' => true, 'queue_max_wait' => 90, 'voicemail_enabled' => true, 'voicemail_message' => 'Deja tu mensaje',
        ])->assertSessionHasNoErrors();

        $s = TelephonySetting::current();
        $this->assertTrue($s->business_hours_enabled);
        $this->assertSame([['open' => '10:00', 'close' => '12:00']], $s->business_hours['7']);
        $this->assertSame(90, $s->queue_max_wait);
        $this->assertTrue($s->voicemail_enabled);

        $hours['1'] = [['open' => '18:00', 'close' => '09:00']];
        $this->actingAs(User::factory()->admin()->create())->put(route('settings.telephony.update'), [
            'is_enabled' => true, 'provider' => 'twilio', 'inbound_mode' => 'browser', 'ring_seconds' => 20,
            'business_hours_enabled' => true, 'business_hours' => $hours,
        ])->assertSessionHasErrors('business_hours');
    }
}
