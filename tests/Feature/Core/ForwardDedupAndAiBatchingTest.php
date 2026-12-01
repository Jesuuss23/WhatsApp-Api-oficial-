<?php

namespace Tests\Feature\Core;

use App\Jobs\DownloadMetaMediaJob;
use App\Jobs\ProcessAiResponseJob;
use App\Models\AiSetting;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Services\WhatsApp\MediaConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Reenviar sin duplicar archivos, carpeta «official/» y respuestas de la IA
 * agrupadas cuando el cliente escribe varios mensajes seguidos.
 */
class ForwardDedupAndAiBatchingTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        Storage::fake('public');
        config(['services.whatsapp.token' => 'token-de-prueba-largo', 'services.whatsapp.phone_number_id' => '123']);
        $this->agent = User::factory()->admin()->create();
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);
        $this->conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
    }

    private function incoming(string $text, string $type = 'text'): Message
    {
        return Message::create([
            'conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id,
            'direccion' => 'incoming', 'tipo' => $type, 'estado' => 'delivered', 'texto_cuerpo' => $text,
        ]);
    }

    public function test_forwarding_a_file_reuses_the_original_and_the_gallery_lists_it_once(): void
    {
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]])]);
        Storage::disk('public')->put('official/received/images/ab/foto.jpg', 'JPEGDATA');
        $photo = $this->incoming('Mi comprobante', 'image');
        MessageAttachment::create(['message_id' => $photo->id, 'ruta_archivo' => 'official/received/images/ab/foto.jpg', 'mime_type' => 'image/jpeg', 'nombre_original' => 'foto.jpg']);
        $a = Contact::create(['whatsapp_id' => '51922222222']);
        $b = Contact::create(['whatsapp_id' => '51933333333']);

        $this->actingAs($this->agent)->postJson(route('chat.forward', $this->conversation->id), ['message_id' => $photo->id, 'target_contact_ids' => [$a->id, $b->id]])
            ->assertOk()->assertJson(['sent' => 2]);

        $this->assertSame(['official/received/images/ab/foto.jpg'], Storage::disk('public')->allFiles(), 'ninguna copia en disco');
        $this->assertSame(3, MessageAttachment::where('ruta_archivo', 'official/received/images/ab/foto.jpg')->count());
        $this->assertSame(2, Message::where('direccion', 'outgoing')->where('estado', 'sent')->count(), 'sale por la cola normal');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && ($r['image']['link'] ?? null) === asset('storage/official/received/images/ab/foto.jpg') && $r['to'] === '51922222222');

        $this->actingAs($this->agent)->getJson('/api/media/gallery?type=all')->assertOk()->assertJsonCount(1);
    }

    public function test_uploads_and_downloads_are_stored_once_by_content_under_official(): void
    {
        Http::fake(fn (Request $r) => match (true) {
            str_contains($r->url(), 'lookaside.fbsbx.com') => Http::response('JPEGDATA'),
            str_contains($r->url(), '/MEDIA') => Http::response(['url' => 'https://lookaside.fbsbx.com/x', 'mime_type' => 'image/jpeg', 'file_size' => 8]),
            default => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        });
        $this->incoming('hola');
        $send = fn () => $this->actingAs($this->agent)->post(route('chat.send', $this->conversation->id), [
            'tipo' => 'document', 'file' => UploadedFile::fake()->createWithContent('lista.pdf', '%PDF-1.4 lista de precios'),
        ], ['Accept' => 'application/json'])->assertSuccessful();
        $send();
        $send();

        $files = Storage::disk('public')->allFiles();
        $this->assertCount(1, $files, 'el mismo archivo subido dos veces queda una sola vez');
        $this->assertStringStartsWith('official/sending/', $files[0]);

        $one = $this->incoming('', 'image');
        $two = $this->incoming('', 'image');
        (new DownloadMetaMediaJob($one->id, 'MEDIA1', 'image'))->handle();
        (new DownloadMetaMediaJob($two->id, 'MEDIA2', 'image'))->handle();
        $paths = MessageAttachment::whereIn('message_id', [$one->id, $two->id])->pluck('ruta_archivo')->unique();
        $this->assertCount(1, $paths, 'la misma foto recibida dos veces se guarda una vez');
        $this->assertStringStartsWith('official/received/images/', $paths->first());
    }

    public function test_converting_audio_never_deletes_the_shared_original(): void
    {
        Storage::disk('public')->put('official/sending/aa/nota.webm', 'WEBM');
        Storage::disk('public')->put('official/sending/aa/nota.ogg', 'OGG');

        [$path, $mime] = app(MediaConverter::class)->prepare('audio', 'official/sending/aa/nota.webm', 'audio/webm');

        $this->assertSame('official/sending/aa/nota.ogg', $path, 'reutiliza la conversión que ya existe');
        $this->assertSame('audio/ogg', $mime);
        $this->assertTrue(Storage::disk('public')->exists('official/sending/aa/nota.webm'), 'el original sigue: otros mensajes lo usan');
    }

    public function test_ai_waits_until_the_customer_stops_typing_and_answers_the_burst_once(): void
    {
        config(['queue.default' => 'redis']); // con un worker real la espera se hace con release()
        \Illuminate\Support\Facades\Queue::fake();
        AiSetting::current()->update(['provider' => 'openai', 'api_key' => 'sk-test', 'debounce_seconds' => 8, 'is_global_active' => true]);
        Http::fake([
            'api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'Claro, te ayudo con todo.']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]]),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);

        $this->incoming('hola');
        $this->incoming('quiero cuy');
        $this->incoming('para hoy');
        $last = $this->incoming('a SJL');

        $job = (new ProcessAiResponseJob($this->conversation->id, $last->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $job->assertReleased();
        $this->assertCount(0, Http::recorded(fn (Request $r) => str_contains($r->url(), 'openai')), 'no responde mientras el cliente escribe');

        $this->travel(9)->seconds();
        $job = (new ProcessAiResponseJob($this->conversation->id, $last->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $requests = Http::recorded(fn (Request $r) => str_contains($r->url(), 'openai'))->map(fn ($p) => $p[0]);
        $this->assertCount(1, $requests, 'una sola respuesta para los 4 mensajes');
        $prompt = json_encode($requests->first()['messages']);
        foreach (['hola', 'quiero cuy', 'para hoy', 'a SJL'] as $text) {
            $this->assertStringContainsString($text, $prompt);
        }
        $this->assertSame(1, Message::where('direccion', 'outgoing')->count());
    }

    public function test_reply_is_dropped_if_the_customer_wrote_again_while_the_ai_was_thinking(): void
    {
        AiSetting::current()->update(['provider' => 'openai', 'api_key' => 'sk-test', 'debounce_seconds' => 0, 'is_global_active' => true]);
        $first = $this->incoming('hola');
        $wroteAgain = false;
        Http::fake([
            'api.openai.com/*' => function () use (&$wroteAgain) {
                if (! $wroteAgain) {
                    $wroteAgain = true;
                    $this->incoming('y cuánto cuesta el delivery?'); // llega mientras la IA genera
                }

                return Http::response(['choices' => [['message' => ['content' => 'Respuesta']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]]);
            },
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);

        app()->call([new ProcessAiResponseJob($this->conversation->id, $first->id), 'handle']);
        $this->assertSame(0, Message::where('direccion', 'outgoing')->count(), 'esa respuesta se descarta');

        $second = Message::where('direccion', 'incoming')->latest('id')->first();
        app()->call([new ProcessAiResponseJob($this->conversation->id, $second->id), 'handle']);
        $this->assertSame(1, Message::where('direccion', 'outgoing')->count());
        $prompt = json_encode(Http::recorded(fn (Request $r) => str_contains($r->url(), 'openai'))->last()[0]['messages']);
        $this->assertStringContainsString('hola', $prompt);
        $this->assertStringContainsString('delivery', $prompt);
    }
}
