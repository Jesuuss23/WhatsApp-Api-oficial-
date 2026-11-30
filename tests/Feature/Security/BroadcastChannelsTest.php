<?php

namespace Tests\Feature\Security;

use App\Models\InternalConversation;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BroadcastChannelsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => '1',
        ]);
        app(BroadcastManager::class)->forgetDrivers();
        require base_path('routes/channels.php');
    }

    private function auth(?User $user, string $channel)
    {
        if ($user) {
            $this->actingAs($user);
        }

        return $this->post('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-'.$channel,
        ]);
    }

    public function test_guests_cannot_listen_to_conversations(): void
    {
        $this->auth(null, 'conversation.1')->assertForbidden();
    }

    public function test_asesor_can_listen_and_repartidor_cannot(): void
    {
        $this->auth(User::factory()->role('Asesor')->create(), 'conversations')->assertOk();
        $this->auth(User::factory()->role('Repartidor')->create(), 'conversations')->assertForbidden();
    }

    public function test_internal_conversation_only_for_participants(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create();
        $conversation = InternalConversation::create(['is_group' => false]);
        $conversation->users()->sync([$a->id, $b->id]);

        $this->auth($a, "internal-conversation.{$conversation->id}")->assertOk();
        $this->auth($c, "internal-conversation.{$conversation->id}")->assertForbidden();
    }

    public function test_internal_inbox_is_personal(): void
    {
        [$a, $b] = User::factory()->count(2)->create();

        $this->auth($a, "internal-inbox.{$a->id}")->assertOk();
        $this->auth($a, "internal-inbox.{$b->id}")->assertForbidden();
    }
}
