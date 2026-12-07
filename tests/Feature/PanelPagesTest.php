<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Comprueba que las pantallas principales cargan con una base de datos nueva.
 */
class PanelPagesTest extends TestCase
{
    use RefreshDatabase;

    public static function pages(): array
    {
        return [
            ['/dashboard'], ['/chat'], ['/ai-alerts'], ['/files'], ['/delivery'],
            ['/admin/products'], ['/ai-settings'], ['/ia-sections'], ['/flows'], ['/flows/runs'],
            ['/tags'], ['/admin/tag-rules'], ['/admin/quick-replies'], ['/admin/export'],
            ['/admin/users'], ['/internal-chat'], ['/profile'], ['/notifications'], ['/settings/alerts'],
            ['/settings/catalog'], ['/settings/system'], ['/settings/order-sync'], ['/settings/customer-messages'],
            ['/settings'], ['/delivery/dispatch'], ['/delivery/schedules'],
            ['/reports'], ['/reports/ai'], ['/delivery/settlement'], ['/settings/chat-routing'], ['/ai-prompt'], ['/ai-turns'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_admin_can_open_page(string $url): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get($url)
            ->assertOk();
    }
}
