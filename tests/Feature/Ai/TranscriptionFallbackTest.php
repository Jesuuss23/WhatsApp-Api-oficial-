<?php

namespace Tests\Feature\Ai;

use App\Models\AiSetting;
use App\Models\User;
use App\Services\TranscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** Transcripción con respaldo: Groq (gsk_) → OpenAI Whisper → Gemini. */
class TranscriptionFallbackTest extends TestCase
{
    use RefreshDatabase;

    private string $audio;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.api_key' => null, 'services.gemini.api_key' => null, 'services.groq.api_key' => null]);
        $this->audio = tempnam(sys_get_temp_dir(), 'audio').'.ogg';
        file_put_contents($this->audio, 'OggS-audio-de-prueba');
    }

    protected function tearDown(): void
    {
        @unlink($this->audio);
        parent::tearDown();
    }

    private function geminiReply(string $text)
    {
        return Http::response(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]]);
    }

    public function test_falls_back_to_gemini_when_openai_returns_429(): void
    {
        AiSetting::current()->update(['provider' => 'gemini', 'api_key' => 'AIza-motor', 'transcription_api_key' => 'sk-sin-saldo']);
        Http::fake([
            'api.openai.com/*' => Http::response(['error' => ['message' => 'You exceeded your current quota']], 429),
            'generativelanguage.googleapis.com/*' => $this->geminiReply("Quiero dos tortas para el sábado\n"),
        ]);
        Log::spy();

        $this->assertSame('Quiero dos tortas para el sábado', (new TranscriptionService)->transcribe($this->audio));

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.openai.com/v1/audio/transcriptions') && $r->hasHeader('Authorization', 'Bearer sk-sin-saldo'));
        Http::assertSent(function (Request $r) {
            $part = $r['contents'][0]['parts'][1]['inline_data'] ?? [];

            return str_contains($r->url(), 'models/gemini-2.5-flash:generateContent')
                && $r->hasHeader('x-goog-api-key', 'AIza-motor')
                && $r['contents'][0]['parts'][0]['text'] === TranscriptionService::GEMINI_PROMPT
                && $part['mime_type'] === 'audio/ogg'
                && base64_decode($part['data']) === 'OggS-audio-de-prueba';
        });
        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx) => $msg === 'Transcripción con respaldo' && $ctx['provider'] === 'gemini' && $ctx['failed'] === ['openai']);
    }

    public function test_falls_back_to_gemini_on_network_error(): void
    {
        AiSetting::current()->update(['provider' => 'gemini', 'api_key' => 'AIza-motor', 'transcription_api_key' => 'sk-ok']);
        Http::fake([
            'api.openai.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'),
            'generativelanguage.googleapis.com/*' => $this->geminiReply('Hola'),
        ]);

        $this->assertSame('Hola', (new TranscriptionService)->transcribe($this->audio));
    }

    public function test_uses_gemini_when_there_is_no_openai_key(): void
    {
        AiSetting::current()->update(['provider' => 'anthropic', 'api_key' => 'sk-ant-x', 'transcription_api_key' => null]);
        config(['services.gemini.api_key' => 'AIza-env']);
        Http::fake(['generativelanguage.googleapis.com/*' => $this->geminiReply('Buenas tardes')]);

        $this->assertSame(['gemini' => 'AIza-env'], AiSetting::current()->transcriptionKeys());
        $this->assertSame('Buenas tardes', (new TranscriptionService)->transcribe($this->audio));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'openai.com'));
    }

    public function test_groq_key_goes_to_groq_first(): void
    {
        AiSetting::current()->update(['provider' => 'openai', 'api_key' => 'sk-motor', 'transcription_api_key' => 'gsk_groq']);
        Http::fake(['api.groq.com/*' => Http::response(['text' => 'Desde Groq'])]);

        $this->assertSame(['groq' => 'gsk_groq', 'openai' => 'sk-motor'], AiSetting::current()->transcriptionKeys());
        $this->assertSame('Desde Groq', (new TranscriptionService)->transcribe($this->audio));
        Http::assertSent(fn (Request $r) => $r->url() === TranscriptionService::GROQ_URL && $r->hasHeader('Authorization', 'Bearer gsk_groq')
            && collect($r->data())->contains(fn ($f) => ($f['name'] ?? null) === 'model' && $f['contents'] === 'whisper-large-v3-turbo'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'openai.com'));
    }

    public function test_returns_null_when_every_provider_fails(): void
    {
        AiSetting::current()->update(['provider' => 'gemini', 'api_key' => 'AIza-motor', 'transcription_api_key' => 'sk-x']);
        Http::fake(['*' => Http::response('error', 500)]);

        $this->assertNull((new TranscriptionService)->transcribe($this->audio));
    }

    public function test_dictation_is_available_with_only_a_gemini_key(): void
    {
        AiSetting::current()->update(['provider' => 'gemini', 'api_key' => 'AIza-motor', 'transcription_api_key' => null]);
        Http::fake(['generativelanguage.googleapis.com/*' => $this->geminiReply('¿Quién vendió más?')]);
        $boss = User::factory()->role('Supervisor')->create();

        $this->actingAs($boss)->get(route('audit.index'))->assertInertia(fn ($page) => $page->where('canDictate', true));
        $this->actingAs($boss)->post(route('audit.transcribe'), ['audio' => UploadedFile::fake()->create('pregunta.webm', 20, 'audio/webm')])
            ->assertOk()->assertJson(['text' => '¿Quién vendió más?']);
    }

    public function test_dictation_is_hidden_without_any_key(): void
    {
        AiSetting::current()->update(['provider' => 'anthropic', 'api_key' => 'sk-ant-x', 'transcription_api_key' => null]);
        $boss = User::factory()->role('Supervisor')->create();

        $this->actingAs($boss)->get(route('audit.index'))->assertInertia(fn ($page) => $page->where('canDictate', false));
        $this->actingAs($boss)->post(route('audit.transcribe'), ['audio' => UploadedFile::fake()->create('pregunta.webm', 20, 'audio/webm')])->assertStatus(422);
    }
}
