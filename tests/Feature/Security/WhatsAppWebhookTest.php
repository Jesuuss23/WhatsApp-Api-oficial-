<?php

namespace Tests\Feature\Security;

use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.app_secret' => 'secreto-de-prueba',
            'services.whatsapp.verify_token' => 'token-de-verificacion',
        ]);

        Queue::fake();
    }

    private function payload(): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'contacts' => [['wa_id' => '51900000001', 'profile' => ['name' => 'Cliente']]],
                        'messages' => [[
                            'from' => '51900000001',
                            'id' => 'wamid.TEST1',
                            'type' => 'text',
                            'text' => ['body' => 'Hola'],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function signed(array $payload, string $secret = 'secreto-de-prueba'): array
    {
        $body = json_encode($payload);

        return [$body, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, $secret), 'Content-Type' => 'application/json']];
    }

    public function test_rejects_webhook_without_signature(): void
    {
        $this->postJson('/webhook/whatsapp', $this->payload())->assertForbidden();

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_rejects_webhook_with_wrong_signature(): void
    {
        [$body, $headers] = $this->signed($this->payload(), 'otro-secreto');

        $this->call('POST', '/webhook/whatsapp', [], [], [], $this->serverHeaders($headers), $body)
            ->assertForbidden();

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_rejects_everything_when_app_secret_is_missing(): void
    {
        config(['services.whatsapp.app_secret' => null]);
        [$body, $headers] = $this->signed($this->payload(), '');

        $this->call('POST', '/webhook/whatsapp', [], [], [], $this->serverHeaders($headers), $body)
            ->assertStatus(503);
    }

    public function test_accepts_webhook_with_valid_signature(): void
    {
        [$body, $headers] = $this->signed($this->payload());

        $this->call('POST', '/webhook/whatsapp', [], [], [], $this->serverHeaders($headers), $body)
            ->assertOk();

        $this->assertSame(1, Message::where('meta_message_id', 'wamid.TEST1')->count());
    }

    public function test_unsigned_test_endpoint_no_longer_exists(): void
    {
        $this->postJson('/webhook/test-ad', $this->payload())->assertNotFound();
    }

    public function test_verification_requires_configured_token(): void
    {
        $this->get('/webhook/whatsapp?hub_mode=subscribe&hub_verify_token=token-de-verificacion&hub_challenge=12345')
            ->assertOk()
            ->assertSee('12345');

        $this->get('/webhook/whatsapp?hub_mode=subscribe&hub_verify_token=incorrecto&hub_challenge=12345')
            ->assertForbidden();
    }

    private function serverHeaders(array $headers): array
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $value;
        }

        return $server;
    }
}
