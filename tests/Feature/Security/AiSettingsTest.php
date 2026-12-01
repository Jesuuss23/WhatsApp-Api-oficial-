<?php

namespace Tests\Feature\Security;

use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_update_only_accepts_known_fields(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/ai-settings/update', [
            'id' => 999,
            'bot_name' => 'Asistente',
            'read_audio_enabled' => false,
        ])->assertRedirect();

        $settings = AiSetting::firstOrFail();
        $this->assertSame(1, AiSetting::count());
        $this->assertSame('Asistente', $settings->bot_name);
        $this->assertFalse($settings->read_audio_enabled);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai_settings.updated']);
    }
}
