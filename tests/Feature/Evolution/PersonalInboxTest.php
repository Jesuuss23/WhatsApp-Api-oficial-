<?php

namespace Tests\Feature\Evolution;

use App\Jobs\ProcessAiResponseJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EvolutionSetting;
use App\Models\EvolutionWebhookEvent;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\PersonalAccount;
use App\Models\PersonalMessage;
use App\Models\User;
use App\Services\Evolution\PersonalInbox;
use App\Services\WhatsApp\MediaConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bandeja única: los números personales (Evolution) entran al chat como una
 * línea más, los atiende el equipo (sin IA) y las respuestas salen por el mismo número.
 */
class PersonalInboxTest extends TestCase
{
    use RefreshDatabase;

    private PersonalAccount $account;

    private User $owner;

    /** Respuestas extra de Evolution por fragmento de URL (las pruebas de historial las llenan). */
    private array $evo = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([\App\Events\MessageReceived::class, \App\Events\MessageSent::class, \App\Events\MessageStatusUpdated::class, \App\Events\ConversationUpdated::class]);
        Storage::fake('public');
        Http::fake(fn (Request $r) => collect($this->evo)->first(fn ($v, $k) => str_contains($r->url(), $k)) ?? match (true) {
            str_contains($r->url(), '/message/send') => Http::response(['key' => ['id' => 'EVO-OUT-1', 'fromMe' => true]], 201),
            str_contains($r->url(), 'graph.facebook.com') => Http::response(['messages' => [['id' => 'wamid.1']]]),
            str_contains($r->url(), '/chat/getBase64FromMediaMessage/') => Http::response(['base64' => base64_encode('JPEGDATA'), 'mimetype' => 'image/jpeg', 'fileName' => null]),
            default => Http::response(['status' => 'SUCCESS']),
        });
        EvolutionSetting::create(['base_url' => 'https://evo.test', 'api_key' => 'GLOBAL-KEY']);
        $this->owner = User::factory()->role('Asesor')->create();
        $this->account = PersonalAccount::create([
            'name' => 'Celular ventas', 'user_id' => $this->owner->id, 'instance_token' => 'TOK', 'status' => 'connected',
            'min_delay_seconds' => 5, 'max_delay_seconds' => 9, 'daily_limit' => 100,
        ]);
    }

    private function upsert(array $item)
    {
        $response = $this->postJson(route('webhooks.evolution', $this->account->webhook_token), [
            'event' => 'messages.upsert', 'instance' => $this->account->instance_name, 'data' => $item,
        ], ['x-crm-token' => $this->account->webhook_token])->assertOk();
        $this->assertNull(EvolutionWebhookEvent::latest('id')->value('error'), 'el aviso se procesa sin errores');

        return $response;
    }

    private function text(string $id, string $body, string $jid = '51987654321@s.whatsapp.net', bool $fromMe = false, array $key = []): array
    {
        return ['key' => ['remoteJid' => $jid, 'fromMe' => $fromMe, 'id' => $id] + $key, 'pushName' => 'Rosa', 'message' => ['conversation' => $body], 'messageTimestamp' => now()->timestamp];
    }

    public function test_an_incoming_message_opens_a_chat_for_the_team_without_ai(): void
    {
        Bus::fake([ProcessAiResponseJob::class]);

        $this->upsert($this->text('AAA1', 'Hola, ¿tienen pollo entero?'));

        $conversation = Conversation::firstOrFail();
        $this->assertSame('humano', $conversation->estado, 'lo atiende el equipo');
        $this->assertSame($this->account->id, $conversation->personal_account_id);
        $message = Message::firstOrFail();
        $this->assertSame('incoming', $message->direccion);
        $this->assertSame('Hola, ¿tienen pollo entero?', $message->texto_cuerpo);
        $this->assertSame('evo:AAA1', $message->meta_message_id);
        $this->assertSame($this->account->id, $message->personal_account_id);
        $this->assertSame('Rosa', Contact::first()->nombre_whatsapp);
        Bus::assertNotDispatched(ProcessAiResponseJob::class);

        // El mismo aviso repetido no duplica el mensaje.
        $this->upsert($this->text('AAA1', 'Hola, ¿tienen pollo entero?'));
        $this->assertSame(1, Message::count());
    }

    public function test_groups_status_and_lid_chats_are_handled(): void
    {
        $this->upsert($this->text('G1', 'Hola grupo', '120363111@g.us'));
        $this->upsert($this->text('S1', 'estado', 'status@broadcast'));
        $this->assertSame(0, Message::count(), 'grupos y estados no entran');

        $this->upsert($this->text('L1', 'Escribo desde un chat nuevo', '1234567890@lid', key: ['remoteJidAlt' => '51911111111@s.whatsapp.net']));
        $this->assertSame('51911111111', Contact::sole()->whatsapp_id);

        // Reacciones y avisos del sistema no son mensajes del chat.
        $this->upsert(['key' => ['remoteJid' => '51911111111@s.whatsapp.net', 'fromMe' => false, 'id' => 'R1'], 'message' => ['reactionMessage' => ['text' => '👍']]]);
        $this->assertSame(1, Message::count());
    }

    public function test_incoming_messages_from_anonymous_lid_chats_land_in_the_same_chat_as_the_phone_replies(): void
    {
        \App\Models\AiSetting::current()->update(['read_audio_enabled' => true, 'transcription_api_key' => 'sk-test-transcribe']);
        $this->evo = [
            'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'Mándame la ubicación']),
            '/chat/getBase64FromMediaMessage/' => Http::response(['base64' => base64_encode('OGGDATA'), 'mimetype' => 'audio/ogg; codecs=opus', 'fileName' => null]),
        ];

        // Lo que se escribe desde el celular trae el «@lid» y el número aparte.
        $this->upsert($this->text('OUT1', 'Hola, te escribo yo', '208833445566@lid', fromMe: true, key: ['remoteJidAlt' => '51972230491@s.whatsapp.net', 'addressingMode' => 'lid']));
        $chat = Conversation::sole();
        $this->assertSame('208833445566@lid', Contact::sole()->whatsapp_lid, 'se recuerda el id anónimo del cliente');

        // La respuesta del cliente llega con el número en otro campo, según la versión de Evolution.
        $this->upsert($this->text('IN1', 'Hola!', '208833445566@lid', key: ['senderPn' => '51972230491@s.whatsapp.net']));
        $this->upsert($this->text('IN2', 'Con dispositivo', '208833445566@lid', key: ['remoteJidAlt' => '51972230491:12@s.whatsapp.net']));
        $this->upsert(['key' => ['remoteJid' => '208833445566@lid', 'fromMe' => false, 'id' => 'IN3'], 'senderPn' => '51972230491', 'pushName' => 'Rosa', 'message' => ['conversation' => 'En el mensaje']]);
        // Y a veces llega solo con el «@lid»: se usa el número ya conocido.
        $this->upsert($this->text('IN4', 'Solo lid', '208833445566@lid'));

        $this->assertSame(1, Conversation::count(), 'todo queda en un solo chat');
        $this->assertSame(1, Contact::count());
        $this->assertSame(['Hola, te escribo yo', 'Hola!', 'Con dispositivo', 'En el mensaje', 'Solo lid'], Message::orderBy('id')->pluck('texto_cuerpo')->all());
        $this->assertSame(['outgoing', 'incoming', 'incoming', 'incoming', 'incoming'], Message::orderBy('id')->pluck('direccion')->all());
        $this->assertSame(4, $chat->fresh()->unread_count);

        // Una nota de voz entrante por «@lid»: se guarda, se descarga y se transcribe para la IA.
        $this->upsert(['key' => ['remoteJid' => '208833445566@lid', 'fromMe' => false, 'id' => 'AUD9'], 'message' => [
            'audioMessage' => ['mimetype' => 'audio/ogg; codecs=opus', 'ptt' => true, 'seconds' => 3],
        ]]);
        $audio = Message::where('meta_message_id', 'evo:AUD9')->sole();
        $this->assertSame($chat->id, $audio->conversation_id);
        $this->assertSame('incoming', $audio->direccion);
        $this->assertSame('OGGDATA', Storage::disk('public')->get(MessageAttachment::where('message_id', $audio->id)->sole()->ruta_archivo));
        $this->assertSame('Mándame la ubicación', $audio->fresh()->transcripcion);
        $this->assertSame('[Nota de voz transcrita] Mándame la ubicación', \App\Services\Ai\ConversationTranscript::describe($audio->fresh()));
    }

    public function test_messages_that_arrive_only_with_the_anonymous_lid_are_kept_and_join_the_number_later(): void
    {
        \App\Models\AiSetting::current()->update(['read_audio_enabled' => true, 'transcription_api_key' => 'sk-test-transcribe']);
        $this->evo = [
            'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'Para mañana temprano']),
            '/chat/getBase64FromMediaMessage/' => Http::response(['base64' => base64_encode('OGGDATA'), 'mimetype' => 'audio/ogg; codecs=opus', 'fileName' => null]),
        ];

        // Un cliente nuevo escribe y el aviso trae solo su «@lid»: igual entra a la bandeja.
        $this->upsert(['key' => ['remoteJid' => '263509212446827@lid', 'fromMe' => false, 'id' => 'LID1'], 'pushName' => 'Nuevo', 'message' => ['conversation' => '¿Hacen delivery?']]);
        $anonymous = Contact::sole();
        $this->assertSame('263509212446827@lid', $anonymous->whatsapp_id);
        $this->assertSame('263509212446827@lid', $anonymous->whatsapp_lid);
        $chat = Conversation::sole();
        $this->assertSame($this->account->id, $chat->personal_account_id);
        $this->assertSame('incoming', Message::sole()->direccion);
        $this->assertSame(1, $chat->fresh()->unread_count);
        $this->assertNull(EvolutionWebhookEvent::latest('id')->value('error'));
        $this->actingAs($this->owner)->getJson(route('chat.list', ['personal' => $this->account->id]))->assertOk()
            ->assertJsonPath('items.0.contact_name', 'Nuevo');

        // Su nota de voz también: se descarga y se transcribe para la IA.
        $this->upsert(['key' => ['remoteJid' => '263509212446827@lid', 'fromMe' => false, 'id' => 'LID2'], 'message' => [
            'audioMessage' => ['mimetype' => 'audio/ogg; codecs=opus', 'ptt' => true, 'seconds' => 2],
        ]]);
        $audio = Message::where('meta_message_id', 'evo:LID2')->sole();
        $this->assertSame($chat->id, $audio->conversation_id);
        $this->assertSame('OGGDATA', Storage::disk('public')->get(MessageAttachment::where('message_id', $audio->id)->sole()->ruta_archivo));
        $this->assertSame('Para mañana temprano', $audio->fresh()->transcripcion);

        // Se le responde desde la bandeja: sale por el número personal hacia su «@lid».
        $this->actingAs($this->owner)->postJson(route('chat.send', $chat->id), ['message' => 'Sí, ¿a qué distrito?'])->assertSuccessful();
        $this->assertSame('263509212446827@lid', \App\Models\PersonalMessage::latest('id')->value('remote_jid'));

        // El cliente ya existía con su número (por ejemplo, en la línea oficial).
        $known = Contact::create(['whatsapp_id' => '51955000111', 'nombre_whatsapp' => 'Rosa']);
        Conversation::create(['contact_id' => $known->id, 'estado' => 'bot']);

        // Cuando un aviso trae el número, el chat anónimo pasa a ese contacto, con todo su historial.
        $this->upsert($this->text('LID3', 'Soy Rosa', '263509212446827@lid', key: ['remoteJidAlt' => '51955000111@s.whatsapp.net']));
        $this->assertNull(Contact::where('whatsapp_id', '263509212446827@lid')->first(), 'ya no queda el contacto anónimo');
        $this->assertSame('263509212446827@lid', $known->fresh()->whatsapp_lid);
        $personal = Conversation::where('personal_account_id', $this->account->id)->sole();
        $this->assertSame($known->id, $personal->contact_id);
        $this->assertSame(4, Message::where('conversation_id', $personal->id)->where('contact_id', $known->id)->count());
        $this->assertSame(2, Conversation::count(), 'el chat oficial sigue aparte');

        // Y los siguientes avisos solo con «@lid» ya caen en el número.
        $this->upsert($this->text('LID4', 'Gracias', '263509212446827@lid'));
        $this->assertSame($personal->id, Message::where('meta_message_id', 'evo:LID4')->value('conversation_id'));
        $this->assertSame(1, Contact::where('whatsapp_lid', '263509212446827@lid')->count());
    }

    public function test_a_lid_only_chat_joins_the_open_chat_the_number_already_had_on_that_line(): void
    {
        $this->upsert($this->text('A1', 'Hola desde el número', '51955000222@s.whatsapp.net'));
        $this->upsert(['key' => ['remoteJid' => '99887766@lid', 'fromMe' => false, 'id' => 'A2'], 'message' => ['conversation' => 'Hola desde el lid']]);
        $this->assertSame(2, Conversation::count());

        $this->upsert($this->text('A3', 'Ya con los dos', '99887766@lid', key: ['senderPn' => '51955000222@s.whatsapp.net']));

        $chat = Conversation::sole();
        $this->assertSame(['Hola desde el número', 'Hola desde el lid', 'Ya con los dos'], Message::where('conversation_id', $chat->id)->orderBy('id')->pluck('texto_cuerpo')->all());
        $this->assertSame(3, $chat->unread_count);
        $this->assertSame('51955000222', Contact::sole()->whatsapp_id);
    }

    public function test_messages_that_failed_before_can_be_recovered_with_their_time(): void
    {
        // Avisos guardados en el registro que antes no entraron (solo traían el «@lid»).
        $sent = now()->subHours(2)->startOfMinute();
        EvolutionWebhookEvent::create(['personal_account_id' => $this->account->id, 'event' => 'messages.upsert', 'error' => 'No llegó el número del cliente', 'payload' => [
            'event' => 'messages.upsert',
            'data' => ['key' => ['remoteJid' => '777000111@lid', 'fromMe' => false, 'id' => 'LOST1'], 'pushName' => 'Nuevo', 'message' => ['conversation' => '¿Hacen delivery?'], 'messageTimestamp' => $sent->timestamp],
        ]]);

        $this->artisan('personal-whatsapp:recover-messages')->expectsOutputToContain('Mensajes recuperados: 1')->assertSuccessful();
        $lost = Message::where('meta_message_id', 'evo:LOST1')->sole();
        $this->assertSame('¿Hacen delivery?', $lost->texto_cuerpo);
        $this->assertSame('incoming', $lost->direccion);
        $this->assertTrue($lost->created_at->equalTo($sent), 'conserva la hora en que lo escribió');
        $this->assertNull(EvolutionWebhookEvent::sole()->error);

        // Correrlo otra vez no duplica nada.
        $this->artisan('personal-whatsapp:recover-messages')->expectsOutputToContain('Mensajes recuperados: 0')->assertSuccessful();
        $this->assertSame(1, Message::count());
    }

    public function test_campaigns_and_automations_only_use_official_lines(): void
    {
        config(['services.whatsapp.token' => 'token-de-prueba-largo', 'services.whatsapp.phone_number_id' => '123']);
        // Clientes que solo hablaron con el número personal: uno con número y otro solo con «@lid».
        $this->upsert($this->text('P1', 'Hola amigo', '51911100001@s.whatsapp.net'));
        $this->upsert($this->text('P2', 'Hola', '555444333@lid'));
        $personalOnly = Contact::where('whatsapp_id', '51911100001')->sole();
        // Cliente de la línea oficial, y otro que habló por los dos.
        $official = Contact::create(['whatsapp_id' => '51911100002']);
        Conversation::create(['contact_id' => $official->id, 'estado' => 'bot']);
        $both = Contact::create(['whatsapp_id' => '51911100003']);
        Conversation::create(['contact_id' => $both->id, 'estado' => 'bot']);
        Conversation::create(['contact_id' => $both->id, 'estado' => 'humano', 'personal_account_id' => $this->account->id]);
        // Cliente sin chats (por ejemplo, importado o de un pedido): es de la línea oficial.
        $imported = Contact::create(['whatsapp_id' => '51911100004']);

        $campaigns = app(\App\Services\Messaging\CampaignService::class);
        $this->assertEqualsCanonicalizing([$official->id, $both->id, $imported->id], $campaigns->audience([])->pluck('id')->all(), 'la campaña no llega a quienes solo usan Evolution');
        // «Escribieron en los últimos días» cuenta solo los mensajes de la línea oficial.
        $this->assertSame([], $campaigns->audience(['active_days' => 7])->pluck('id')->all());
        $this->assertFalse(\App\Services\Messaging\CustomerNotifier::reachable(Contact::where('whatsapp_id', '555444333@lid')->sole()));

        // Un aviso automático pedido sobre un chat personal sale por el chat oficial del cliente, nunca por Evolution.
        $personalChat = Conversation::where('contact_id', $personalOnly->id)->sole();
        $message = app(\App\Services\Ai\BotMessenger::class)->text($personalChat, 'Tu pedido salió', 'notice');
        $this->assertNull($message->conversation->personal_account_id);
        $this->assertNotSame($personalChat->id, $message->conversation_id);
        $this->assertSame(0, \App\Models\PersonalMessage::count());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/message/send'));

        // La etiqueta 24H (ventana de la línea oficial) no se pone por chats personales.
        Message::query()->update(['created_at' => now()->subDays(2)]);
        Message::where('conversation_id', '!=', $personalChat->id)->delete();
        $this->artisan('tags:inactive-contacts')->assertSuccessful();
        $this->assertSame(0, \DB::table('contact_tag')->count());
    }

    public function test_the_dashboard_only_shows_personal_chats_to_users_allowed_on_the_number(): void
    {
        $this->upsert($this->text('W1', '¿Me respondes?'));
        Conversation::sole()->forceFill(['updated_at' => now()->subHours(3)])->saveQuietly();
        $admin = User::factory()->admin()->create();
        $helper = User::factory()->role('Asesor')->create();

        $this->actingAs($this->owner)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn ($p) => $p->has('waiting', 1)->where('waiting.0.name', 'Rosa')->where('chat.unread', 1)->where('chat.open', 1));
        foreach ([$admin, $helper] as $user) {
            $this->actingAs($user)->get(route('dashboard'))->assertOk()
                ->assertInertia(fn ($p) => $p->has('waiting', 0)->where('chat.unread', 0)->where('chat.open', 0));
        }

        // Con permiso del dueño, ya lo ve.
        $this->account->users()->attach($helper->id);
        $this->actingAs($helper)->get(route('dashboard'))->assertOk()->assertInertia(fn ($p) => $p->has('waiting', 1));
    }

    public function test_photos_are_downloaded_from_evolution(): void
    {
        $this->upsert(['key' => ['remoteJid' => '51987654321@s.whatsapp.net', 'fromMe' => false, 'id' => 'IMG1'], 'message' => [
            'imageMessage' => ['caption' => 'Mi comprobante', 'mimetype' => 'image/jpeg'],
        ]]);

        $message = Message::sole();
        $this->assertSame('image', $message->tipo);
        $attachment = MessageAttachment::sole();
        $this->assertSame($message->id, $attachment->message_id);
        $this->assertStringStartsWith('evolution/received/images/', $attachment->ruta_archivo);
        $this->assertSame('JPEGDATA', Storage::disk('public')->get($attachment->ruta_archivo));
        // Se pide con el mensaje completo: Evolution lo descifra aunque no guarde mensajes.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/chat/getBase64FromMediaMessage/') && $r['message']['key']['id'] === 'IMG1'
            && $r['message']['message']['imageMessage']['mimetype'] === 'image/jpeg');
    }

    public function test_media_that_comes_inside_the_webhook_is_saved_right_away(): void
    {
        $this->upsert(['key' => ['remoteJid' => '51987654321@s.whatsapp.net', 'fromMe' => false, 'id' => 'IMG2'], 'message' => [
            'imageMessage' => ['mimetype' => 'image/png'],
            'base64' => base64_encode('PNGDATA'),
        ]]);

        $attachment = MessageAttachment::sole();
        $this->assertSame('PNGDATA', Storage::disk('public')->get($attachment->ruta_archivo));
        $this->assertSame('image/png', $attachment->mime_type);
        $this->assertStringEndsWith('.png', $attachment->ruta_archivo);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/chat/getBase64FromMediaMessage/'));
        $this->assertArrayNotHasKey('base64', EvolutionWebhookEvent::latest('id')->first()->payload['data']['message'], 'el registro no guarda el archivo');
    }

    public function test_voice_notes_are_saved_transcribed_and_read_by_the_ai_as_text(): void
    {
        \App\Models\AiSetting::current()->update(['read_audio_enabled' => true, 'transcription_api_key' => 'sk-test-transcribe']);
        $this->evo = [
            'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'Quiero dos cuyes para el sábado']),
            '/chat/getBase64FromMediaMessage/' => Http::response(['base64' => base64_encode('OGGDATA'), 'mimetype' => 'audio/ogg; codecs=opus', 'fileName' => null]),
        ];

        $this->upsert(['key' => ['remoteJid' => '51987654321@s.whatsapp.net', 'fromMe' => false, 'id' => 'AUD1'], 'message' => [
            'audioMessage' => ['mimetype' => 'audio/ogg; codecs=opus', 'ptt' => true, 'seconds' => 4],
        ]]);

        $message = Message::sole();
        $this->assertSame('audio', $message->tipo);
        $attachment = MessageAttachment::sole();
        $this->assertStringStartsWith('evolution/received/audios/', $attachment->ruta_archivo);
        $this->assertStringEndsWith('.ogg', $attachment->ruta_archivo);
        $this->assertSame('audio/ogg', $attachment->mime_type);
        $this->assertSame('OGGDATA', Storage::disk('public')->get($attachment->ruta_archivo));

        $this->assertSame('Quiero dos cuyes para el sábado', $message->fresh()->transcripcion);
        $this->assertSame('Quiero dos cuyes para el sábado', \App\Support\MessagePresenter::toArray($message->fresh())['transcripcion']);
        // La IA recibe el texto, no el audio.
        $this->assertSame('[Nota de voz transcrita] Quiero dos cuyes para el sábado', \App\Services\Ai\ConversationTranscript::describe($message->fresh()));
        $built = app(\App\Services\Ai\ConversationTranscript::class)->build($message->conversation, \App\Models\AiSetting::current(), collect([$message->fresh()]));
        $this->assertSame('Quiero dos cuyes para el sábado', $built['text']);
        $this->assertSame('[Nota de voz transcrita] Quiero dos cuyes para el sábado', end($built['messages'])['content']);
    }

    public function test_photos_and_audios_sent_from_the_phone_are_kept(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $this->evo = ['/chat/getBase64FromMediaMessage/' => Http::response(['base64' => base64_encode('PHONEAUDIO'), 'mimetype' => 'audio/ogg', 'fileName' => null])];

        $this->upsert(['key' => ['remoteJid' => '51987654321@s.whatsapp.net', 'fromMe' => true, 'id' => 'PAUD1'], 'message' => [
            'audioMessage' => ['mimetype' => 'audio/ogg; codecs=opus', 'ptt' => true],
        ]]);

        $message = Message::where('meta_message_id', 'evo:PAUD1')->sole();
        $this->assertSame('outgoing', $message->direccion);
        $this->assertNull($message->texto_cuerpo);
        $attachment = $message->attachments()->sole();
        $this->assertStringStartsWith('evolution/sent/audios/', $attachment->ruta_archivo);
        $this->assertSame('PHONEAUDIO', Storage::disk('public')->get($attachment->ruta_archivo));
        // Lo escrito desde el celular no figura como de la IA.
        $this->assertSame('Celular · Celular ventas', \App\Support\MessagePresenter::toArray($message)['sender']);
    }

    public function test_voice_notes_from_the_inbox_go_out_as_whatsapp_audio(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $this->evo = ['/message/sendWhatsAppAudio/' => Http::response(['key' => ['id' => 'EVO-AUD-1', 'fromMe' => true]], 201)];
        $conversation = Conversation::sole();

        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('nota.ogg', 'OGGVOICE');
        $this->actingAs($this->owner)->post(route('chat.send', $conversation->id), ['tipo' => 'audio', 'file' => $file], ['Accept' => 'application/json'])->assertSuccessful();
        (new \App\Jobs\ProcessPersonalQueueJob($this->account->id))->handle(app(\App\Services\Evolution\EvolutionClient::class));

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/message/sendWhatsAppAudio/') && base64_decode($r['audio']) === 'OGGVOICE');
        $this->assertSame('EVO-AUD-1', PersonalMessage::sole()->evolution_message_id);
        $this->assertNotNull(Message::where('direccion', 'outgoing')->where('tipo', 'audio')->sole()->attachments()->first());
    }

    public function test_a_reply_from_the_inbox_goes_out_by_the_same_number_and_its_status_comes_back(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $conversation = Conversation::sole();

        $response = $this->actingAs($this->owner)->postJson(route('chat.send', $conversation->id), ['message' => 'Sí, a S/ 25 el kilo'])->assertSuccessful();
        $message = Message::findOrFail($response->json('message.id'));

        $queued = PersonalMessage::sole();
        $this->assertSame($message->id, $queued->message_id);
        $this->assertSame('Sí, a S/ 25 el kilo', $queued->body);
        $this->assertSame('51987654321', $queued->remote_jid);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com'));

        // La cola del número lo envía (aquí la cola es inmediata) y el estado vuelve al chat.
        $message->refresh();
        $this->assertSame('sent', $message->estado);
        $this->assertSame('evo:EVO-OUT-1', $message->meta_message_id);

        // Entregado y leído llegan por MESSAGES_UPDATE.
        $this->postJson(route('webhooks.evolution', $this->account->webhook_token), [
            'event' => 'messages.update', 'instance' => $this->account->instance_name,
            'data' => ['keyId' => 'EVO-OUT-1', 'remoteJid' => '51987654321@s.whatsapp.net', 'fromMe' => true, 'status' => 'READ'],
        ], ['x-crm-token' => $this->account->webhook_token])->assertOk();
        $this->assertSame('read', $message->fresh()->estado);

        // El aviso de «mensaje enviado desde el teléfono» de ese mismo envío no se duplica.
        $this->upsert($this->text('EVO-OUT-1', 'Sí, a S/ 25 el kilo', fromMe: true));
        $this->assertSame(2, Message::count());
    }

    public function test_messages_written_on_the_phone_are_kept_in_the_chat(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $this->upsert($this->text('PHONE1', 'Te escribo desde el celular', fromMe: true));

        $message = Message::where('meta_message_id', 'evo:PHONE1')->sole();
        $this->assertSame('outgoing', $message->direccion);
        $this->assertSame('phone', $message->origin);
        $this->assertSame('Te escribo desde el celular', $message->texto_cuerpo);

        // Un chat empezado desde el teléfono también entra a la bandeja, por ese número y sin IA.
        $this->upsert($this->text('PHONE2', 'Hola primo', '51900000000@s.whatsapp.net', fromMe: true));
        $this->assertSame(2, Conversation::count());
        $started = Conversation::whereHas('contact', fn ($q) => $q->where('whatsapp_id', '51900000000'))->sole();
        $this->assertSame('humano', $started->estado);
        $this->assertSame($this->account->id, $started->personal_account_id);
    }

    public function test_history_is_imported_without_unread_counts_or_duplicates(): void
    {
        $old = now()->subDays(3)->timestamp;
        $this->evo = [
            '/chat/findChats/' => Http::response([
                ['remoteJid' => '51911111111@s.whatsapp.net', 'pushName' => 'Lucía', 'updatedAt' => now()->subDays(3)->toIso8601String()],
                ['remoteJid' => '120363@g.us', 'pushName' => 'Grupo familia'],
            ]),
            '/chat/findMessages/' => Http::response(['messages' => ['total' => 3, 'pages' => 1, 'currentPage' => 1, 'records' => [
                ['key' => ['id' => 'H3', 'fromMe' => true, 'remoteJid' => '51911111111@s.whatsapp.net'], 'message' => ['conversation' => 'Mañana te lo llevo'], 'messageTimestamp' => $old + 120],
                ['key' => ['id' => 'H2', 'fromMe' => false, 'remoteJid' => '51911111111@s.whatsapp.net'], 'pushName' => 'Lucía', 'message' => ['imageMessage' => ['caption' => 'este']], 'messageTimestamp' => $old + 60],
                ['key' => ['id' => 'H1', 'fromMe' => false, 'remoteJid' => '51911111111@s.whatsapp.net'], 'pushName' => 'Lucía', 'message' => ['conversation' => 'Hola, ¿tienen cuy?'], 'messageTimestamp' => $old],
            ]]]),
            '/webhook/set/' => Http::response(['webhook' => ['enabled' => true]]),
        ];

        $result = app(\App\Services\Evolution\PersonalHistory::class)->import($this->account);
        $this->assertSame(['chats' => 1, 'messages' => 3], $result);
        // Otra vez no duplica.
        $this->assertSame(['chats' => 0, 'messages' => 0], app(\App\Services\Evolution\PersonalHistory::class)->import($this->account));

        $conversation = Conversation::sole();
        $this->assertSame('humano', $conversation->estado);
        $this->assertSame($this->account->id, $conversation->personal_account_id);
        $this->assertSame('Lucía', $conversation->contact->nombre_whatsapp);
        $this->assertSame(0, (int) $conversation->contact->contador_sin_leer);
        $this->assertSame($old + 120, $conversation->updated_at->timestamp, 'la lista se ordena por la fecha del historial');

        $messages = Message::where('conversation_id', $conversation->id)->orderBy('created_at')->get();
        $this->assertSame(['incoming', 'incoming', 'outgoing'], $messages->pluck('direccion')->all());
        $this->assertSame('📷 Foto este', $messages[1]->texto_cuerpo);
        $this->assertSame('phone', $messages[2]->origin);
        $this->assertSame($old, $messages[0]->created_at->timestamp);
        $this->assertNotNull($this->account->fresh()->history_imported_at);
    }

    public function test_connecting_resyncs_the_webhook_and_history_comes_with_messages_set(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->postJson(route('webhooks.evolution', $this->account->webhook_token), [
            'event' => 'connection.update', 'instance' => $this->account->instance_name, 'data' => ['state' => 'open', 'wuid' => '51902235011@s.whatsapp.net'],
        ])->assertOk();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/webhook/set/') && in_array('MESSAGES_UPSERT', $r['webhook']['events'], true) && in_array('MESSAGES_SET', $r['webhook']['events'], true));
        $this->assertNotNull($this->account->fresh()->webhook_synced_at);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ImportPersonalHistoryJob::class);

        $this->postJson(route('webhooks.evolution', $this->account->webhook_token), [
            'event' => 'messages.set', 'instance' => $this->account->instance_name,
            'data' => ['messages' => [$this->text('SET1', 'Mensaje de ayer') + ['messageTimestamp' => now()->subDay()->timestamp]]],
        ])->assertOk();
        $this->assertSame('Mensaje de ayer', Message::where('meta_message_id', 'evo:SET1')->value('texto_cuerpo'));
        $this->assertSame(0, (int) Conversation::sole()->contact->contador_sin_leer);
    }

    public function test_pending_numbers_get_their_webhook_and_history_from_the_scheduler(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->artisan('personal-whatsapp:sync-webhooks --pending')->assertSuccessful();

        $this->assertNotNull($this->account->fresh()->webhook_synced_at);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ImportPersonalHistoryJob::class, 1);
    }

    public function test_a_new_chat_can_start_from_a_connected_personal_number_without_template(): void
    {
        $this->actingAs($this->owner)->post(route('chat.new-conversation'), [
            'phone' => '+51 955 111 222', 'personal_account_id' => $this->account->id, 'message' => 'Hola, te escribo de la granja',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $conversation = Conversation::sole();
        $this->assertSame('51955111222', $conversation->contact->whatsapp_id);
        $this->assertSame($this->account->id, $conversation->personal_account_id);
        $this->assertSame('Hola, te escribo de la granja', Message::sole()->texto_cuerpo);
        $this->assertSame(1, PersonalMessage::count(), 'sale por la cola del número');

        $this->account->update(['status' => 'disconnected']);
        $this->actingAs($this->owner)->post(route('chat.new-conversation'), [
            'phone' => '51955111333', 'personal_account_id' => $this->account->id, 'message' => 'Hola',
        ])->assertSessionHasErrors('personal_account_id');

        $stranger = User::factory()->role('Asesor')->create();
        $this->actingAs($stranger)->post(route('chat.new-conversation'), [
            'phone' => '51955111333', 'personal_account_id' => $this->account->id, 'message' => 'Hola',
        ])->assertSessionHasErrors('personal_account_id');
    }

    public function test_inbox_lists_only_working_lines_and_filters_by_type(): void
    {
        config(['services.whatsapp.token' => 'token-de-prueba-largo', 'services.whatsapp.phone_number_id' => '123']);
        \App\Models\WhatsAppAccount::create(['name' => 'Canal 1', 'phone_number_id' => '111', 'access_token' => 'x', 'is_active' => true, 'is_default' => true]);
        \App\Models\WhatsAppAccount::create(['name' => 'Raquel', 'phone_number_id' => '910359200', 'access_token' => 'x', 'is_active' => true, 'is_default' => false, 'last_error' => 'Unsupported get request']);
        $off = PersonalAccount::create(['name' => 'Apagado', 'user_id' => $this->owner->id, 'status' => 'disconnected', 'min_delay_seconds' => 5, 'max_delay_seconds' => 9, 'daily_limit' => 100]);

        $this->upsert($this->text('AAA1', 'Hola'));
        $contact = \App\Models\Contact::create(['whatsapp_id' => '51933333333']);
        Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);

        $this->actingAs($this->owner)->get(route('chat.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('inbox.lines', fn ($lines) => collect($lines)->pluck('name')->all() === ['Canal 1'])
                ->where('inbox.personal', fn ($p) => collect($p)->pluck('name')->all() === ['Celular ventas']));

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get(route('chat.index', ['linea' => 'api']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('filters.linea', 'api')
                ->where('conversations.items', fn ($items) => collect($items)->pluck('whatsapp_id')->all() === ['51933333333']));
        $this->actingAs($this->owner)->get(route('chat.index', ['personal' => 'todos']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('conversations.items', fn ($items) => collect($items)->pluck('whatsapp_id')->all() === ['51987654321']));
        $this->assertFalse($off->isConnected());
    }

    public function test_a_disconnected_number_fails_the_reply_with_a_clear_reason(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $this->account->update(['status' => 'disconnected']);

        $response = $this->actingAs($this->owner)->postJson(route('chat.send', Conversation::sole()->id), ['message' => 'Hola'])->assertSuccessful();

        $message = Message::findOrFail($response->json('message.id'));
        $this->assertSame('failed', $message->estado);
        $this->assertStringContainsString('desconectado', $message->error_message);
        $this->assertSame(0, PersonalMessage::count());
    }

    public function test_automatic_notices_keep_using_the_official_line(): void
    {
        config(['services.whatsapp.token' => 'token-de-prueba-largo', 'services.whatsapp.phone_number_id' => '123']);
        $this->upsert($this->text('AAA1', 'Hola'));
        $conversation = Conversation::sole();

        [$message] = app(\App\Services\WhatsApp\OutboundMessageService::class)->queue($conversation, ['type' => 'text', 'text' => 'Tu pedido salió']);
        (new SendWhatsAppMessageJob($message->id))->handle(app(MediaConverter::class));

        $this->assertSame(0, PersonalMessage::count());
        $this->assertSame('wamid.1', $message->fresh()->meta_message_id);
    }

    public function test_each_number_keeps_its_own_chat_and_marks_the_other(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $personal = Conversation::sole();

        // El mismo cliente escribe a la línea oficial: es otro chat, no se mezcla.
        app(\App\Services\WebhookService::class)->process(['entry' => [['changes' => [['value' => [
            'contacts' => [['profile' => ['name' => 'Rosa'], 'wa_id' => '51987654321']],
            'messages' => [['from' => '51987654321', 'id' => 'wamid.IN', 'timestamp' => now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Ahora por la oficial']]],
        ]]]]]]);
        $official = Conversation::whereKeyNot($personal->id)->sole();
        $this->assertNull($official->personal_account_id);
        $this->assertSame($this->account->id, $personal->fresh()->personal_account_id, 'el chat personal sigue por el número personal');
        $this->assertSame($official->id, Message::where('meta_message_id', 'wamid.IN')->value('conversation_id'));
        $this->assertSame(1, $official->unread_count);
        $this->assertSame(1, $personal->fresh()->unread_count);

        // Otro mensaje por el número personal vuelve a su chat.
        $this->upsert($this->text('AAA2', 'otra'));
        $this->assertSame($personal->id, Message::where('meta_message_id', 'evo:AAA2')->value('conversation_id'));

        // Cada chat avisa que el cliente también habló por el otro número.
        $admin = $this->owner;
        $this->actingAs($admin)->getJson(route('chat.list'))->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.other_lines', 1);
        $this->actingAs($admin)->getJson(route('chat.list', ['personal' => 'todos']))->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.other_lines', 1);
        $this->actingAs($admin)->get(route('chat.show', $official->id))->assertOk()
            ->assertInertia(fn ($page) => $page->where('active.other_lines.0.conversation_id', $personal->id)
                ->where('active.other_lines.0.line', 'Celular ventas (Evolution)'));

        // Leer un chat no marca como leído el otro.
        $this->actingAs($admin)->postJson(route('chat.read', $official->id))->assertSuccessful();
        $this->assertSame(0, $official->fresh()->unread_count);
        $this->assertSame(2, $personal->fresh()->unread_count);
    }

    public function test_only_users_of_the_number_see_its_chats(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $conversation = Conversation::sole();
        $other = User::factory()->role('Asesor')->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($other)->getJson(route('chat.list', ['personal' => 'todos']))->assertOk()->assertJsonCount(0, 'items');
        $this->actingAs($other)->get(route('chat.show', $conversation->id))->assertNotFound();
        $this->actingAs($other)->postJson(route('chat.send', $conversation->id), ['message' => 'x'])->assertNotFound();

        // «Todas» es solo la API de WhatsApp; los chats de Evolution están en su pestaña.
        $this->actingAs($this->owner)->getJson(route('chat.list'))->assertOk()->assertJsonCount(0, 'items');
        $this->actingAs($this->owner)->getJson(route('chat.list', ['personal' => 'todos']))->assertOk()->assertJsonPath('items.0.personal_line', 'Celular ventas');
        $this->actingAs($this->owner)->getJson(route('chat.list', ['linea' => 1]))->assertOk()->assertJsonCount(0, 'items');
        $this->actingAs($this->owner)->getJson(route('chat.list', ['personal' => $this->account->id]))->assertOk()->assertJsonCount(1, 'items');

        $this->account->users()->attach($other->id);
        $this->actingAs($other)->getJson(route('chat.list', ['personal' => 'todos']))->assertOk()->assertJsonCount(1, 'items');
        $this->actingAs($other)->get(route('chat.show', $conversation->id))->assertOk()
            ->assertInertia(fn ($page) => $page->where('active.personal_line_id', $this->account->id)->where('active.window_open', true));
    }

    public function test_admins_cannot_see_or_use_a_personal_number_unless_its_owner_allows_it(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $conversation = Conversation::sole();
        $admin = User::factory()->administrator()->create();
        $super = User::factory()->admin()->create();

        foreach ([$admin, $super] as $user) {
            $this->actingAs($user)->getJson(route('chat.list', ['personal' => 'todos']))->assertOk()->assertJsonCount(0, 'items');
            $this->actingAs($user)->getJson(route('chat.list', ['personal' => $this->account->id]))->assertOk()->assertJsonCount(0, 'items');
            $this->actingAs($user)->get(route('chat.show', $conversation->id))->assertNotFound();
            $this->actingAs($user)->postJson(route('chat.send', $conversation->id), ['message' => 'desde otro'])->assertNotFound();
            $this->actingAs($user)->post(route('chat.new-conversation'), [
                'phone' => '51955111333', 'personal_account_id' => $this->account->id, 'message' => 'Hola',
            ])->assertSessionHasErrors('personal_account_id');
            $this->actingAs($user)->get(route('chat.index'))->assertOk()
                ->assertInertia(fn ($page) => $page->where('inbox.personal', []));
            $this->assertFalse($this->account->canUse($user));
        }
        $this->assertSame(0, \App\Models\PersonalMessage::count(), 'nada salió por el número');

        // Cuando el dueño lo autoriza en «Ajustes», ya puede verlo y escribir.
        $this->actingAs($this->owner)->put(route('personal-whatsapp.update', $this->account), [
            'name' => 'Celular ventas', 'min_delay_seconds' => 5, 'max_delay_seconds' => 9, 'daily_limit' => 100, 'user_ids' => [$admin->id],
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->getJson(route('chat.list', ['personal' => 'todos']))->assertOk()->assertJsonCount(1, 'items');
        $this->actingAs($admin)->get(route('chat.show', $conversation->id))->assertOk();
        $this->actingAs($super)->get(route('chat.show', $conversation->id))->assertNotFound();
    }

    public function test_the_webhooks_of_existing_numbers_can_be_updated_to_receive_messages(): void
    {
        $this->artisan('personal-whatsapp:sync-webhooks')->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/webhook/set/'.$this->account->instance_name)
            && in_array('MESSAGES_UPSERT', $r['webhook']['events'], true));
    }

    public function test_line_tabs_count_unread_chats_per_line_for_each_user(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $official = Contact::create(['whatsapp_id' => '51922222222', 'contador_sin_leer' => 2]);
        Conversation::create(['contact_id' => $official->id, 'estado' => 'bot', 'unread_count' => 2]);
        $other = User::factory()->role('Asesor')->create();

        // «Todas» cuenta solo la API de WhatsApp.
        $this->actingAs($this->owner)->getJson(route('chat.line-counts'))->assertOk()
            ->assertJsonPath('all', 1)
            ->assertJsonPath('personal.'.$this->account->id, 1);
        $this->actingAs($other)->getJson(route('chat.line-counts'))->assertOk()
            ->assertJsonPath('all', 1)
            ->assertJsonMissingPath('personal.'.$this->account->id);

        $this->actingAs($this->owner)->get(route('chat.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('inbox.personal.0.name', 'Celular ventas')->where('inbox.unread', 2));
        $this->actingAs($other)->get(route('chat.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('inbox.personal', [])->where('inbox.unread', 1));
    }

    public function test_old_mixed_chats_are_split_by_number(): void
    {
        $this->upsert($this->text('AAA1', 'Hola por el personal'));
        $mixed = Conversation::sole();
        Message::create(['conversation_id' => $mixed->id, 'contact_id' => $mixed->contact_id, 'meta_message_id' => 'wamid.OLD', 'direccion' => 'incoming', 'tipo' => 'text', 'estado' => 'delivered', 'texto_cuerpo' => 'Hola por la oficial']);
        Message::create(['conversation_id' => $mixed->id, 'contact_id' => $mixed->contact_id, 'direccion' => 'outgoing', 'tipo' => 'note', 'estado' => 'sent', 'texto_cuerpo' => 'nota interna']);

        (require database_path('migrations/2026_12_28_000009_split_mixed_line_conversations.php'))->up();

        $official = Conversation::whereKeyNot($mixed->id)->sole();
        $this->assertNull($official->personal_account_id);
        $this->assertSame($official->id, Message::where('meta_message_id', 'wamid.OLD')->value('conversation_id'));
        $this->assertSame($mixed->id, Message::where('meta_message_id', 'evo:AAA1')->value('conversation_id'));
        $this->assertSame($mixed->id, Message::where('texto_cuerpo', 'nota interna')->value('conversation_id'));
    }
}
