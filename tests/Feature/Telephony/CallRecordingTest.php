<?php

namespace Tests\Feature\Telephony;

use App\Jobs\DownloadCallRecordingJob;
use App\Jobs\TranscribeCallJob;
use App\Models\AiSetting;
use App\Models\Call;
use App\Models\TelephonyAgent;
use App\Models\TelephonySetting;
use App\Models\User;
use App\Services\Ai\AiEngine;
use App\Services\Telephony\TwilioClient;
use App\Services\TranscriptionService;
use App\Support\MediaStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class CallRecordingTest extends TestCase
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
            'record_calls' => true,
        ], $overrides));

        return TelephonySetting::current();
    }

    private function twilio(string $name, array $params, array $query = [])
    {
        $url = route($name, ['token' => TelephonySetting::current()->webhook_token] + $query);

        return $this->post($url, $params, ['X-Twilio-Signature' => TwilioClient::signature(self::TOKEN, $url, $params)]);
    }

    private function recordedCall(array $attrs = []): Call
    {
        return Call::create(array_merge([
            'provider_sid' => 'CA1', 'from' => '+51911111111', 'to' => '+15550001111',
            'status' => 'completed', 'outcome' => 'answered', 'started_at' => now(),
        ], $attrs));
    }

    public function test_recorded_calls_play_the_notice_and_record_the_dial(): void
    {
        $this->configure();
        $agent = User::factory()->role('Asesor')->create();
        TelephonyAgent::for($agent)->update(['is_available' => true, 'last_seen_at' => now()]);

        $xml = $this->twilio('webhooks.voice', ['CallSid' => 'CA1', 'From' => '+51911111111', 'To' => '+15550001111'])->getContent();

        $this->assertStringContainsString(TelephonySetting::DEFAULT_RECORDING_NOTICE, $xml);
        $this->assertStringContainsString('record="record-from-answer-dual"', $xml);
        $this->assertStringContainsString('recordingStatusCallback="'.route('webhooks.voice.recording', TelephonySetting::current()->webhook_token).'"', $xml);
        $this->assertLessThan(strpos($xml, '<Dial'), strpos($xml, TelephonySetting::DEFAULT_RECORDING_NOTICE));
    }

    public function test_nothing_is_recorded_when_recording_is_off(): void
    {
        $this->configure(['record_calls' => false, 'inbound_mode' => 'forward', 'forward_to' => '+51900000001']);

        $xml = $this->twilio('webhooks.voice', ['CallSid' => 'CA1', 'From' => '+51911111111', 'To' => '+15550001111'])->getContent();

        $this->assertStringNotContainsString('record=', $xml);
        $this->assertStringNotContainsString(TelephonySetting::DEFAULT_RECORDING_NOTICE, $xml);
    }

    public function test_the_recording_is_downloaded_deleted_from_twilio_and_transcribed(): void
    {
        Queue::fake();
        $this->configure(['recording_delete_remote' => true, 'recording_transcribe' => true]);
        AiSetting::current()->update(['transcription_api_key' => 'sk-audios']);
        $call = $this->recordedCall();

        $this->twilio('webhooks.voice.recording', [
            'CallSid' => 'CA1', 'RecordingSid' => 'RE9', 'RecordingStatus' => 'completed', 'RecordingDuration' => '65',
            'RecordingUrl' => 'https://api.twilio.com/2010-04-01/Accounts/AC1/Recordings/RE9',
        ])->assertNoContent();

        $call->refresh();
        $this->assertSame('RE9', $call->recording_sid);
        $this->assertSame(65, $call->recording_duration);
        Queue::assertPushed(DownloadCallRecordingJob::class, fn ($j) => $j->kind === 'recording');

        Storage::fake('public');
        Http::fake([
            'api.twilio.com/*/Recordings/RE9.mp3' => Http::response('audio-de-la-llamada', 200),
            'api.twilio.com/*/Recordings/RE9.json' => Http::response(null, 204),
        ]);
        (new DownloadCallRecordingJob($call->id, 'recording'))->handle();

        $call->refresh();
        $this->assertStringContainsString('calls/recordings/', $call->recording_path);
        $this->assertSame('audio-de-la-llamada', MediaStore::get($call->recording_path));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/Recordings/RE9.json'));
        Queue::assertPushed(TranscribeCallJob::class);
    }

    public function test_the_transcript_and_ai_summary_are_saved(): void
    {
        Storage::fake('public');
        $this->configure(['recording_transcribe' => true, 'recording_summarize' => true]);
        AiSetting::current()->update(['transcription_api_key' => 'sk-audios', 'provider' => 'openai', 'api_key' => 'sk-ia']);
        $call = $this->recordedCall(['recording_path' => MediaStore::putContents('audio', MediaStore::APP, 'calls/recordings', 'mp3')]);

        $this->mock(TranscriptionService::class)->shouldReceive('transcribe')->once()->andReturn('Hola, quiero saber el precio del polo azul.');
        $this->mock(AiEngine::class)->shouldReceive('complete')->once()->andReturn("- Pregunta por el precio del polo azul.\n- Siguiente paso: enviar precio por WhatsApp.");

        (new TranscribeCallJob($call->id))->handle();

        $call->refresh();
        $this->assertSame('Hola, quiero saber el precio del polo azul.', $call->transcript);
        $this->assertStringContainsString('polo azul', $call->summary);
        $this->assertNotNull($call->transcribed_at);
    }

    public function test_only_supervisors_or_the_agent_who_answered_can_listen(): void
    {
        Storage::fake('public');
        $this->configure();
        $owner = User::factory()->role('Asesor')->create();
        $other = User::factory()->role('Asesor')->create();
        $this->recordedCall([
            'user_id' => $owner->id,
            'recording_path' => MediaStore::putContents('audio', MediaStore::APP, 'calls/recordings', 'mp3'),
            'transcript' => 'texto privado',
        ]);

        $this->actingAs($owner)->get(route('calls.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('calls.data.0.transcript', 'texto privado')->whereNot('calls.data.0.recording', null));
        $this->actingAs($other)->get(route('calls.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('calls.data.0.recording', null)->where('calls.data.0.transcript', null)->where('calls.data.0.recording_hidden', true));
        $this->actingAs(User::factory()->role('Supervisor')->create())->get(route('calls.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('calls.data.0.transcript', 'texto privado'));
    }

    public function test_old_recordings_are_purged_after_the_retention_period(): void
    {
        Storage::fake('public');
        $this->configure(['recording_retention_days' => 30]);
        $oldPath = MediaStore::putContents('audio-viejo', MediaStore::APP, 'calls/recordings', 'mp3');
        $newPath = MediaStore::putContents('audio-nuevo', MediaStore::APP, 'calls/recordings', 'mp3');
        $old = $this->recordedCall(['provider_sid' => 'CA_OLD', 'started_at' => now()->subDays(40), 'recording_path' => $oldPath, 'transcript' => 'se queda']);
        $new = $this->recordedCall(['provider_sid' => 'CA_NEW', 'recording_path' => $newPath]);

        $this->artisan('telephony:purge-recordings')->assertSuccessful();

        $this->assertNull($old->fresh()->recording_path);
        $this->assertSame('se queda', $old->fresh()->transcript);
        $this->assertFalse(MediaStore::exists($oldPath));
        $this->assertSame($newPath, $new->fresh()->recording_path);
        $this->assertTrue(MediaStore::exists($newPath));
    }

    public function test_recording_settings_are_saved(): void
    {
        $this->configure(['record_calls' => false]);

        $this->actingAs(User::factory()->admin()->create())->put(route('settings.telephony.update'), [
            'is_enabled' => true, 'provider' => 'twilio', 'inbound_mode' => 'browser', 'ring_seconds' => 20,
            'record_calls' => true, 'recording_notice' => true, 'recording_notice_text' => 'Grabamos esta llamada.',
            'recording_delete_remote' => false, 'recording_retention_days' => 90, 'recording_transcribe' => true,
        ])->assertSessionHasNoErrors();

        $s = TelephonySetting::current();
        $this->assertTrue($s->record_calls);
        $this->assertSame('Grabamos esta llamada.', $s->recordingNoticeText());
        $this->assertFalse($s->recording_delete_remote);
        $this->assertSame(90, $s->recording_retention_days);
    }
}
