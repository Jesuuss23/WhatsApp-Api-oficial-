<?php

namespace Tests\Feature\Security;

use App\Models\InternalConversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class InternalChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_participants_can_post_in_internal_conversation(): void
    {
        Event::fake();

        [$a, $b, $intruso] = User::factory()->count(3)->create();
        $conversation = InternalConversation::create(['is_group' => false]);
        $conversation->users()->sync([$a->id, $b->id]);

        $this->actingAs($intruso)
            ->post("/internal/conversations/{$conversation->id}/messages", ['message' => 'hola'])
            ->assertForbidden();

        $this->actingAs($a)
            ->post("/internal/conversations/{$conversation->id}/messages", ['message' => 'hola'])
            ->assertRedirect();

        $this->assertDatabaseCount('internal_messages', 1);
    }
}
