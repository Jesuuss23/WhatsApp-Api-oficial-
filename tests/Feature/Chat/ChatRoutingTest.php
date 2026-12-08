<?php

namespace Tests\Feature\Chat;

use App\Models\ChatRoutingSetting;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Chat\ChatRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Plan 14 (parte 1): reparto automático de chats por turno y carga.
 */
class ChatRoutingTest extends TestCase
{
    use RefreshDatabase;

    /** Martes 1 de diciembre, 10:00 en Lima. */
    private const NOW = '2026-12-01 10:00';

    private const WORKDAY = ['1' => [['09:00', '18:00']], '2' => [['09:00', '18:00']], '3' => [['09:00', '18:00']], '4' => [['09:00', '18:00']], '5' => [['09:00', '18:00']]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::NOW, 'America/Lima'));
        ChatRoutingSetting::current()->update(['is_active' => true, 'alert_after_minutes' => 10]);
    }

    private function agent(?array $shift = self::WORKDAY, array $attrs = []): User
    {
        return User::factory()->role('Asesor')->create(['chat_shift' => $shift] + $attrs);
    }

    private function chat(string $estado = 'bot', array $attrs = []): Conversation
    {
        $contact = Contact::create(['whatsapp_id' => '519'.random_int(10000000, 99999999), 'nombre_whatsapp' => 'Rosa']);

        return Conversation::create(['contact_id' => $contact->id, 'estado' => $estado] + $attrs);
    }

    private function openChatsFor(User $user, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->chat('humano', ['user_id' => $user->id]);
        }
    }

    // ------------------------------------------------------------------
    // Turnos
    // ------------------------------------------------------------------

    public function test_shift_check_handles_split_and_overnight_shifts(): void
    {
        $at = fn ($s) => Carbon::parse($s, 'America/Lima');
        $split = ['2' => [['09:00', '13:00'], ['15:00', '19:00']]];

        $this->assertTrue(ChatRouter::onShift($split, $at('2026-12-01 09:00')));
        $this->assertFalse(ChatRouter::onShift($split, $at('2026-12-01 14:00')), 'refrigerio');
        $this->assertFalse(ChatRouter::onShift($split, $at('2026-12-01 19:00')), 'el fin no se incluye');
        $this->assertFalse(ChatRouter::onShift($split, $at('2026-12-02 10:00')), 'miércoles no atiende');

        $night = ['2' => [['22:00', '06:00']]];
        $this->assertTrue(ChatRouter::onShift($night, $at('2026-12-01 23:30')));
        $this->assertTrue(ChatRouter::onShift($night, $at('2026-12-02 05:59')), 'sigue de turno pasada la medianoche');
        $this->assertFalse(ChatRouter::onShift($night, $at('2026-12-02 06:00')));

        $this->assertFalse(ChatRouter::onShift(null));
        $this->assertTrue(ChatRouter::onShift($split, Carbon::parse('2026-12-01 15:30', 'UTC')), 'se compara en hora de Lima (10:30)');
    }

    public function test_shift_from_the_form_is_cleaned(): void
    {
        $clean = ChatRouter::normalizeShift([
            '1' => [['15:00', '19:00'], ['09:00', '13:00']],
            '2' => [['10:00', '10:00'], ['25:00', '26:00'], ['', '']],
            '3' => [['08:00', '09:00'], ['10:00', '11:00'], ['12:00', '13:00'], ['14:00', '15:00']],
            '9' => [['09:00', '10:00']],
        ]);

        $this->assertSame([1 => [['09:00', '13:00'], ['15:00', '19:00']], 3 => [['08:00', '09:00'], ['10:00', '11:00'], ['12:00', '13:00']]], $clean);
        $this->assertNull(ChatRouter::normalizeShift(['1' => []]));
    }

    // ------------------------------------------------------------------
    // Asignación
    // ------------------------------------------------------------------

    public function test_handoff_goes_to_the_least_busy_agent_on_shift(): void
    {
        $busy = $this->agent();
        $free = $this->agent();
        $offShift = $this->agent(['6' => [['09:00', '18:00']]]); // solo sábados
        $paused = $this->agent(self::WORKDAY, ['chat_paused_at' => now()]);
        $this->agent(null); // sin horario
        $this->openChatsFor($busy, 2);
        $this->openChatsFor($free, 1);

        $chat = $this->chat();
        $chat->update(['estado' => 'humano']); // la IA deriva

        $chat->refresh();
        $this->assertSame($free->id, $chat->user_id);
        $this->assertSame('auto', $chat->assigned_by);
        $this->assertNotNull($chat->assigned_at);
        $this->assertSame(1, $free->notifications()->where('data->alert_type', 'chat_assigned')->count());
        $this->assertSame(0, $busy->notifications()->count());
        $this->assertSame(0, Conversation::whereIn('user_id', [$offShift->id, $paused->id])->count());
    }

    public function test_personal_number_chats_are_never_routed_to_other_agents(): void
    {
        $agent = $this->agent();
        $owner = User::factory()->role('Asesor')->create();
        $account = \App\Models\PersonalAccount::create(['name' => 'Celular', 'user_id' => $owner->id, 'status' => 'connected']);

        $chat = $this->chat('humano', ['personal_account_id' => $account->id]);
        $chat->forceFill(['queued_at' => now()->subHour()])->saveQuietly();
        $this->assertNull(app(\App\Services\Chat\ChatRouter::class)->route($chat));
        app(\App\Services\Chat\ChatRouter::class)->routeWaiting();

        $this->assertNull($chat->fresh()->user_id, 'nadie más recibe un chat de un número personal');
        $this->assertSame(0, $agent->notifications()->count());
    }

    public function test_equal_load_rotates_to_whoever_waited_longest(): void
    {
        $a = $this->agent(self::WORKDAY, ['last_chat_assigned_at' => now()->subMinutes(5)]);
        $b = $this->agent(self::WORKDAY, ['last_chat_assigned_at' => now()->subMinutes(30)]);

        $first = $this->chat('humano');
        $this->assertSame($b->id, $first->fresh()->user_id);

        $first->update(['estado' => 'cerrada']); // b vuelve a carga 0, pero acaba de recibir
        $second = $this->chat('pendiente');
        $this->assertSame($a->id, $second->fresh()->user_id);
    }

    public function test_agents_at_their_cap_are_skipped_and_chats_wait_in_queue(): void
    {
        ChatRoutingSetting::current()->update(['default_max_chats' => 2]);
        $agent = $this->agent();
        $roomy = $this->agent(self::WORKDAY, ['max_open_chats' => 3]);
        $this->openChatsFor($agent, 2);
        $this->openChatsFor($roomy, 2);

        $this->assertSame($roomy->id, $this->chat('humano')->fresh()->user_id);

        $waiting = $this->chat('humano');
        $this->assertNull($waiting->fresh()->user_id);
        $this->assertNotNull($waiting->fresh()->queued_at);
    }

    public function test_nothing_happens_while_routing_is_off_or_the_chat_is_taken(): void
    {
        $agent = $this->agent();
        $other = $this->agent();

        $this->assertSame($other->id, $this->chat('humano', ['user_id' => $other->id])->fresh()->user_id);

        ChatRoutingSetting::current()->update(['is_active' => false]);
        $chat = $this->chat('humano');
        $this->assertNull($chat->fresh()->user_id);
        $this->assertNull($chat->fresh()->queued_at);
        $this->assertSame(0, $agent->conversations()->count());
    }

    public function test_queued_chats_are_assigned_when_a_shift_starts_and_supervisor_is_warned_once(): void
    {
        $supervisor = User::factory()->role('Supervisor')->create();
        $early = $this->agent(['2' => [['11:00', '15:00']]]);
        $chat = $this->chat('humano');
        $this->assertNotNull($chat->fresh()->queued_at);

        $this->travel(12)->minutes();
        $this->artisan('chats:route')->assertSuccessful();
        $this->artisan('chats:route')->assertSuccessful();
        $this->assertNull($chat->fresh()->user_id);
        $this->assertSame(1, $supervisor->notifications()->where('data->alert_type', 'chat_waiting')->count());

        $this->travelTo(Carbon::parse('2026-12-01 11:00', 'America/Lima'));
        $this->artisan('chats:route')->assertSuccessful();

        $chat->refresh();
        $this->assertSame($early->id, $chat->user_id);
        $this->assertNull($chat->queued_at);
    }

    public function test_leaving_human_hands_clears_the_queue_and_manual_assignment_is_marked(): void
    {
        $chat = $this->chat('humano');
        $this->assertNotNull($chat->fresh()->queued_at);
        $chat->update(['estado' => 'bot']);
        $this->assertNull($chat->fresh()->queued_at);

        $agent = $this->agent();
        $taken = $this->chat('humano', ['user_id' => $agent->id]);
        $this->actingAs(User::factory()->role('Supervisor')->create())
            ->postJson(route('chat.assign', $taken->id), ['user_id' => $agent->id])->assertOk();
        $this->assertSame('manual', $taken->fresh()->assigned_by);
    }

    // ------------------------------------------------------------------
    // Pantallas
    // ------------------------------------------------------------------

    public function test_agent_can_pause_and_resume_from_the_inbox(): void
    {
        $agent = $this->agent();

        $this->actingAs($agent)->get('/chat')->assertOk()
            ->assertInertia(fn ($page) => $page->where('routing.active', true)->where('routing.reason', null)->where('routing.today', '09:00–18:00'));

        $this->actingAs($agent)->postJson(route('chat.availability'), ['paused' => true])
            ->assertOk()->assertJson(['paused' => true, 'status' => ['reason' => 'En pausa']]);
        $this->assertNull($this->chat('humano')->fresh()->user_id, 'en pausa no recibe');

        $this->actingAs($agent)->postJson(route('chat.availability'), ['paused' => false])->assertOk();
        $this->assertSame(1, $agent->conversations()->count(), 'al volver recibe lo que esperaba');
    }

    public function test_supervisor_sets_shifts_and_turning_routing_on_assigns_recent_open_chats(): void
    {
        ChatRoutingSetting::current()->update(['is_active' => false]);
        $supervisor = User::factory()->role('Supervisor')->create();
        $agent = $this->agent(null);
        $recent = $this->chat('humano');
        $old = $this->chat('humano');
        Conversation::whereKey($old->id)->update(['updated_at' => now()->subDays(3)]);

        $this->actingAs($supervisor)->get('/settings/chat-routing')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Settings/ChatRouting')->where('agents.0.reason', 'Sin horario'));

        $this->actingAs($supervisor)->put(route('chat-routing.agent', $agent), [
            'shift' => ['2' => [['08:00', '12:00']], '3' => []],
            'max_open_chats' => 5,
        ])->assertSessionHas('success');
        $this->assertSame([2 => [['08:00', '12:00']]], $agent->fresh()->chat_shift);

        $this->actingAs($supervisor)->put(route('chat-routing.update'), ['is_active' => true, 'default_max_chats' => null, 'alert_after_minutes' => 15])
            ->assertSessionHas('success');

        $this->assertSame($agent->id, $recent->fresh()->user_id);
        $this->assertNull($old->fresh()->user_id, 'los chats viejos sin movimiento no se reparten');
    }

    public function test_only_supervisors_manage_shifts(): void
    {
        $agent = $this->agent();
        $this->actingAs($agent)->get('/settings/chat-routing')->assertForbidden();
        $this->actingAs($agent)->put(route('chat-routing.agent', $agent), ['shift' => []])->assertForbidden();

        $courier = User::factory()->role('Repartidor')->create();
        $this->actingAs(User::factory()->role('Supervisor')->create())
            ->put(route('chat-routing.agent', $courier), ['shift' => []])->assertStatus(422);
    }
}
