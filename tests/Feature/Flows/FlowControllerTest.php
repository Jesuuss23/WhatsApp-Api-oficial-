<?php

namespace Tests\Feature\Flows;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\User;
use App\Services\Flows\FlowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FlowControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        config(['services.whatsapp.token' => 'token-de-prueba-largo', 'services.whatsapp.phone_number_id' => '123']);
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]])]);
    }

    private function graph(string $text = 'Hola {{nombre}}'): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['event' => 'keyword', 'keywords' => ['hola']], 'selected' => true, 'dimensions' => ['width' => 240]],
                ['id' => 'a', 'type' => 'send_text', 'position' => ['x' => 300.6, 'y' => 0], 'data' => ['text' => $text]],
            ],
            'edges' => [['id' => 'e1', 'source' => 'trigger', 'target' => 'a', 'sourceHandle' => null, 'animated' => true]],
        ];
    }

    private function payload(array $graph): array
    {
        return ['name' => 'Bienvenida', 'description' => null, 'reentry' => 'always', 'cooldown_minutes' => 0, 'pause_ai' => true, 'graph' => $graph];
    }

    public function test_create_edit_save_publish_and_restore(): void
    {
        $this->actingAs($this->admin)->post(route('flows.store'), ['name' => 'Bienvenida'])->assertRedirect();
        $flow = Flow::first();
        $this->assertSame('draft', $flow->status);

        $this->actingAs($this->admin)->get(route('flows.edit', $flow))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Flows/Editor')->has('graph.nodes', 1)->where('catalog.triggers.keyword', 'Palabra clave'));

        // Borrador incompleto: se guarda, pero avisa qué falta.
        $broken = $this->graph('');
        $this->actingAs($this->admin)->putJson(route('flows.update', $flow), $this->payload($broken))
            ->assertOk()->assertJsonPath('saved', true)->assertJsonPath('errors.0.node', 'a');
        $this->actingAs($this->admin)->post(route('flows.publish', $flow))->assertSessionHasErrors('graph');

        $this->actingAs($this->admin)->putJson(route('flows.update', $flow), $this->payload($this->graph()))
            ->assertOk()->assertJsonPath('errors', []);
        $saved = $flow->fresh()->draft_graph;
        // MySQL reordena las claves de una columna JSON: se compara el conjunto, no el orden.
        $this->assertEqualsCanonicalizing(['id', 'type', 'position', 'data'], array_keys($saved['nodes'][0]));
        $this->assertSame('next', $saved['edges'][0]['sourceHandle']);

        $this->actingAs($this->admin)->post(route('flows.publish', $flow), ['note' => 'Primera'])->assertSessionHasNoErrors();
        $flow->refresh();
        $this->assertSame('active', $flow->status);
        $this->assertSame('keyword', $flow->trigger_type);
        $this->assertSame(1, $flow->publishedVersion->version);

        $this->actingAs($this->admin)->putJson(route('flows.update', $flow), $this->payload($this->graph('Versión 2')));
        $this->actingAs($this->admin)->post(route('flows.publish', $flow));
        $v1 = $flow->versions()->where('version', 1)->first();
        $this->actingAs($this->admin)->post(route('flows.restore', [$flow, $v1]))->assertSessionHasNoErrors();
        $this->assertSame('Hola {{nombre}}', $flow->fresh()->publishedVersion->graph['nodes'][1]['data']['text']);
        $this->assertSame(3, $flow->fresh()->publishedVersion->version);

        $this->actingAs($this->admin)->post(route('flows.toggle', $flow));
        $this->assertSame('paused', $flow->fresh()->status);

        $this->actingAs($this->admin)->get(route('flows.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('flows.0.version', 3));
    }

    public function test_test_with_contact_runs_draft_and_shows_history(): void
    {
        $flow = Flow::create(['name' => 'Prueba', 'draft_graph' => $this->graph()]);
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);
        $conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);
        \App\Models\Message::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'direccion' => 'incoming', 'tipo' => 'text', 'estado' => 'delivered', 'texto_cuerpo' => 'hola', 'meta_message_id' => 'wamid.x']);

        $this->actingAs($this->admin)->getJson(route('flows.conversations', ['q' => 'Ros']))
            ->assertOk()->assertJsonPath('0.conversation_id', $conversation->id);

        $runId = $this->actingAs($this->admin)->postJson(route('flows.test', $flow), ['conversation_id' => $conversation->id])
            ->assertOk()->json('run_id');

        $run = FlowRun::find($runId);
        $this->assertTrue($run->is_test);
        $this->assertSame('completed', $run->status);

        $this->actingAs($this->admin)->getJson(route('flows.runs.show', $run))
            ->assertOk()->assertJsonPath('steps.1.detail', 'Hola Rosa')->assertJsonCount(2, 'steps');
        $this->actingAs($this->admin)->get(route('flows.runs.index', ['flow' => $flow->id]))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Flows/Runs')->where('runs.data.0.contact', 'Rosa'));
        $this->actingAs($this->admin)->get(route('flows.edit', ['flow' => $flow, 'run' => $run->id]))->assertOk()
            ->assertInertia(fn ($page) => $page->where('readonly', true)->where('highlight.nodes', ['trigger', 'a']));
    }

    public function test_upload_and_permissions(): void
    {
        Storage::fake('public');
        $this->actingAs($this->admin)->post(route('flows.upload'), ['file' => UploadedFile::fake()->image('menu.jpg')])
            ->assertOk()->assertJsonPath('media_type', 'image');

        $this->actingAs($this->admin)->post(route('flows.upload'), ['file' => UploadedFile::fake()->create('virus.php', 10, 'application/x-php')])
            ->assertSessionHasErrors('file');

        $asesor = User::factory()->role('Asesor')->create();
        $this->actingAs($asesor)->get(route('flows.index'))->assertForbidden();
        $flow = Flow::create(['name' => 'X', 'draft_graph' => FlowService::emptyGraph()]);
        $this->actingAs($asesor)->putJson(route('flows.update', $flow), $this->payload($this->graph()))->assertForbidden();
    }

    public function test_flows_are_tested_only_with_official_line_chats(): void
    {
        $flow = Flow::create(['name' => 'Prueba', 'draft_graph' => $this->graph()]);
        $account = \App\Models\PersonalAccount::create(['name' => 'Celular', 'user_id' => $this->admin->id, 'status' => 'connected']);
        $friend = Contact::create(['whatsapp_id' => '51933300001', 'nombre_whatsapp' => 'Amigo']);
        $personal = Conversation::create(['contact_id' => $friend->id, 'estado' => 'humano', 'personal_account_id' => $account->id]);
        $client = Contact::create(['whatsapp_id' => '51933300002', 'nombre_whatsapp' => 'Cliente']);
        Conversation::create(['contact_id' => $client->id, 'estado' => 'bot']);

        // Para elegir con quién probar solo aparecen chats de la línea oficial.
        $this->actingAs($this->admin)->getJson(route('flows.conversations'))->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.name', 'Cliente');

        // Y no se puede probar en un chat de un número personal (Evolution).
        $this->actingAs($this->admin)->postJson(route('flows.test', $flow), ['conversation_id' => $personal->id])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Los flujos solo funcionan con la línea oficial: elige un chat de la API de WhatsApp.']);
        $this->assertSame(0, FlowRun::count());
        $this->assertSame(0, \App\Models\PersonalMessage::count());
    }
}
