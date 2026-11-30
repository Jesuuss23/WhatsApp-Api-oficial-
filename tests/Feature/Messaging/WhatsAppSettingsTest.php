<?php

namespace Tests\Feature\Messaging;

use App\Models\User;
use App\Models\WhatsAppAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function validData(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Principal',
            'phone_number_id' => '1234567890',
            'business_account_id' => '9876543210',
            'app_id' => '',
            'graph_version' => 'v21.0',
            'access_token' => 'EAAG-token-de-prueba-muy-largo',
            'app_secret' => 'secreto-de-la-app-123',
            'verify_token' => 'token-verificacion-123',
        ], $overrides);
    }

    public function test_only_admin_can_manage_connection(): void
    {
        $supervisor = User::factory()->role('Supervisor')->create();

        $this->actingAs($supervisor)->get('/settings/whatsapp')->assertForbidden();
        $this->actingAs($supervisor)->put('/settings/whatsapp', $this->validData())->assertForbidden();
    }

    public function test_credentials_are_stored_encrypted(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put('/settings/whatsapp', $this->validData())->assertRedirect();

        $raw = DB::table('whatsapp_accounts')->first();
        $this->assertStringNotContainsString('EAAG-token', $raw->access_token);
        $this->assertStringNotContainsString('secreto-de-la-app', $raw->app_secret);
        $this->assertSame('EAAG-token-de-prueba-muy-largo', WhatsAppAccount::current()->access_token);
        $this->assertDatabaseHas('audit_logs', ['action' => 'whatsapp.connected']);
    }

    public function test_blank_secret_keeps_saved_value(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->put('/settings/whatsapp', $this->validData());

        $this->actingAs($admin)->put('/settings/whatsapp', $this->validData(['access_token' => '', 'app_secret' => '', 'name' => 'Ventas']));

        $account = WhatsAppAccount::current();
        $this->assertSame('Ventas', $account->name);
        $this->assertSame('EAAG-token-de-prueba-muy-largo', $account->access_token);
    }

    public function test_page_never_exposes_secrets(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->put('/settings/whatsapp', $this->validData());

        $this->actingAs($admin)->get('/settings/whatsapp')
            ->assertOk()
            ->assertDontSee('EAAG-token-de-prueba-muy-largo')
            ->assertDontSee('secreto-de-la-app-123');
    }

    public function test_connection_test_saves_phone_details(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->put('/settings/whatsapp', $this->validData());

        Http::fake(['graph.facebook.com/v21.0/1234567890*' => Http::response([
            'display_phone_number' => '+51 900 000 000',
            'verified_name' => 'Mi Negocio',
            'quality_rating' => 'GREEN',
        ])]);

        $this->actingAs($admin)->post('/settings/whatsapp/test')->assertSessionHas('success');

        $account = WhatsAppAccount::current();
        $this->assertSame('Mi Negocio', $account->verified_name);
        $this->assertNotNull($account->last_verified_at);
    }

    public function test_webhook_uses_saved_secret_and_verify_token(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->put('/settings/whatsapp', $this->validData());
        auth()->logout();

        $this->get('/webhook/whatsapp?hub_mode=subscribe&hub_verify_token=token-verificacion-123&hub_challenge=ok')
            ->assertOk()->assertSee('ok');

        $body = json_encode(['entry' => []]);
        $this->call('POST', '/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'secreto-de-la-app-123'),
        ], $body)->assertOk();
    }
}
