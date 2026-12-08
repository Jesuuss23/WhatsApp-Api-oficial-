<?php

namespace Tests\Feature\Evolution;

use App\Jobs\ProcessPersonalQueueJob;
use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\Conversation;
use App\Models\EvolutionSetting;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\PersonalAccount;
use App\Models\PersonalChat;
use App\Models\PersonalMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * WhatsApp personal, fase 3: reenviar un mensaje del chat oficial por un
 * número vinculado por QR, sin copiar el archivo y dejando nota interna.
 */
class HybridForwardTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private PersonalAccount $account;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');
        EvolutionSetting::create(['base_url' => 'https://evo.test', 'api_key' => 'GLOBAL-KEY']);
        $this->owner = User::factory()->role('Asesor')->create();
        $this->account = PersonalAccount::create(['name' => 'Ventas', 'user_id' => $this->owner->id, 'instance_token' => 'TOK', 'status' => 'connected']);
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);
        $this->conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'abierta']);
    }

    private function message(string $text, string $type = 'text'): Message
    {
        return Message::create([
            'conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id,
            'direccion' => 'incoming', 'tipo' => $type, 'estado' => 'delivered', 'texto_cuerpo' => $text,
        ]);
    }

    private function forward(array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->postJson(route('personal-whatsapp.forward'), $body + ['account_id' => $this->account->id]);
    }

    public function test_an_image_goes_to_a_group_and_a_typed_number_reusing_the_same_file(): void
    {
        Storage::disk('public')->put('official/received/images/ab/foto.jpg', 'JPEGDATA');
        $photo = $this->message('Comprobante', 'image');
        MessageAttachment::create(['message_id' => $photo->id, 'ruta_archivo' => 'official/received/images/ab/foto.jpg', 'mime_type' => 'image/jpeg', 'nombre_original' => 'foto.jpg']);
        $group = PersonalChat::create(['personal_account_id' => $this->account->id, 'remote_jid' => '120363111@g.us', 'is_group' => true, 'name' => 'Proveedores']);

        $this->forward(['message_id' => $photo->id, 'chat_ids' => [$group->id], 'numbers' => ['+51 987 654 321']])
            ->assertOk()->assertJson(['queued' => 2]);

        $sent = PersonalMessage::orderBy('id')->get();
        $this->assertCount(2, $sent);
        $this->assertSame(['120363111@g.us', '51987654321'], $sent->pluck('remote_jid')->all());
        foreach ($sent as $m) {
            $this->assertSame('image', $m->type);
            $this->assertSame('Comprobante', $m->body);
            $this->assertSame('official/received/images/ab/foto.jpg', $m->media_path);
            $this->assertSame($photo->id, $m->source_message_id);
            $this->assertSame($this->owner->id, $m->user_id);
            $this->assertSame('queued', $m->status);
        }
        $this->assertSame(['official/received/images/ab/foto.jpg'], Storage::disk('public')->allFiles(), 'ninguna copia');
        Queue::assertPushed(ProcessPersonalQueueJob::class);

        $note = ContactNote::sole();
        $this->assertSame($this->conversation->contact_id, $note->contact_id);
        $this->assertStringContainsString('«Ventas»', $note->body);
        $this->assertStringContainsString('Proveedores', $note->body);
        $this->assertStringContainsString('+51987654321', $note->body);
    }

    public function test_text_is_forwarded_and_limits_are_enforced(): void
    {
        $msg = $this->message('Tu pedido sale hoy');
        $this->forward(['message_id' => $msg->id, 'numbers' => ['51922222222']])->assertOk();
        $this->assertSame('Tu pedido sale hoy', PersonalMessage::sole()->body);
        $this->assertSame('text', PersonalMessage::sole()->type);

        $chats = collect(range(1, 3))->map(fn ($i) => PersonalChat::create(['personal_account_id' => $this->account->id, 'remote_jid' => "5193333333{$i}@s.whatsapp.net", 'name' => "C{$i}"]));
        $this->forward(['message_id' => $msg->id, 'chat_ids' => $chats->pluck('id')->all(), 'numbers' => ['51944444441', '51944444442', '51944444443']])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Máximo 5 destinos por reenvío (protege el número contra bloqueos).']);
        $this->forward(['message_id' => $msg->id])->assertStatus(422);
        $this->forward(['message_id' => $msg->id, 'numbers' => ['12']])->assertStatus(422);

        // Un chat de otro número no se acepta como destino.
        $other = PersonalAccount::create(['name' => 'Otro', 'user_id' => $this->owner->id, 'instance_token' => 'T2', 'status' => 'connected']);
        $foreign = PersonalChat::create(['personal_account_id' => $other->id, 'remote_jid' => '120363999@g.us', 'is_group' => true, 'name' => 'Ajeno']);
        $this->forward(['message_id' => $msg->id, 'chat_ids' => [$foreign->id]])->assertStatus(422);

        $this->assertSame(1, PersonalMessage::count());
    }

    public function test_only_allowed_users_and_connected_numbers(): void
    {
        $msg = $this->message('hola');
        $stranger = User::factory()->role('Asesor')->create();
        $this->forward(['message_id' => $msg->id, 'numbers' => ['51922222222']], $stranger)->assertForbidden();

        $this->account->users()->attach($stranger->id);
        $this->forward(['message_id' => $msg->id, 'numbers' => ['51922222222']], $stranger)->assertOk();

        $this->account->update(['status' => 'disconnected']);
        $this->forward(['message_id' => $msg->id, 'numbers' => ['51922222222']])->assertStatus(422)->assertJsonFragment(['message' => '«Ventas» no está conectado.']);
        $this->assertSame(1, PersonalMessage::count());
    }

    public function test_available_lists_only_connected_numbers_the_user_can_use(): void
    {
        PersonalAccount::create(['name' => 'Apagado', 'user_id' => $this->owner->id, 'instance_token' => 'T3', 'status' => 'disconnected']);
        PersonalAccount::create(['name' => 'De otro', 'user_id' => User::factory()->role('Asesor')->create()->id, 'instance_token' => 'T4', 'status' => 'connected']);

        $this->actingAs($this->owner)->getJson(route('personal-whatsapp.available'))->assertOk()
            ->assertJsonCount(1)->assertJsonFragment(['name' => 'Ventas', 'chats_count' => 0]);
        // El administrador tampoco puede usar números ajenos si su dueño no lo autoriza.
        $this->actingAs(User::factory()->admin()->create())->getJson(route('personal-whatsapp.available'))->assertOk()->assertJsonCount(0);
    }
}
