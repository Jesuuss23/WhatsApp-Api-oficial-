<?php

namespace Tests\Feature\Telephony;

use App\Jobs\FetchCallPriceJob;
use App\Models\Call;
use App\Models\Contact;
use App\Models\TelephonyNumber;
use App\Models\TelephonySetting;
use App\Models\User;
use App\Services\Telephony\TelephonyProviders;
use App\Services\Telephony\TelnyxClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelnyxTest extends TestCase
{
    use RefreshDatabase;

    private string $secretKey;

    private string $publicKey;

    private string $apiKey;

    protected function setUp(): void
    {
        parent::setUp();
        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->publicKey = base64_encode(sodium_crypto_sign_publickey($pair));
        // Se arma en tiempo de ejecución para que no parezca una credencial real.
        $this->apiKey = 'KEY'.str_repeat('0A', 20).'_prueba';
    }

    private function configure(array $overrides = []): TelephonySetting
    {
        TelephonySetting::current()->update(array_merge([
            'is_enabled' => true,
            'provider' => 'telnyx',
            'telnyx_api_key' => $this->apiKey,
            'telnyx_public_key' => $this->publicKey,
            'inbound_mode' => 'forward',
            'forward_to' => '+51900000001',
        ], $overrides));

        return TelephonySetting::current();
    }

    /** Aviso de Telnyx firmado con Ed25519 sobre «timestamp|cuerpo». */
    private function telnyx(string $routeName, array $params, ?int $timestamp = null, ?string $secret = null)
    {
        $url = route($routeName, TelephonySetting::current()->webhook_token);
        $body = http_build_query($params);
        $timestamp ??= time();
        $signature = base64_encode(sodium_crypto_sign_detached($timestamp.'|'.$body, $secret ?? $this->secretKey));

        return $this->call('POST', $url, $params, [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_TELNYX_SIGNATURE_ED25519' => $signature,
            'HTTP_TELNYX_TIMESTAMP' => (string) $timestamp,
        ], $body);
    }

    public function test_telnyx_credentials_are_saved_encrypted_and_checked(): void
    {
        Http::fake(['api.telnyx.com/v2/balance' => Http::response(['data' => ['balance' => '12.50', 'currency' => 'USD']])]);

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('settings.telephony.update'), [
                'is_enabled' => true,
                'provider' => 'telnyx',
                'telnyx_api_key' => $this->apiKey,
                'telnyx_public_key' => $this->publicKey,
                'inbound_mode' => 'message',
                'ring_seconds' => 20,
            ])
            ->assertSessionHasNoErrors();

        $settings = TelephonySetting::current();
        $this->assertSame('telnyx', $settings->provider);
        $this->assertSame($this->apiKey, $settings->telnyx_api_key);
        $this->assertNotSame($this->apiKey, \DB::table('telephony_settings')->value('telnyx_api_key'));
        $this->assertNotSame($this->publicKey, \DB::table('telephony_settings')->value('telnyx_public_key'));
        $this->assertNotNull($settings->last_verified_at);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer '.$this->apiKey));

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('settings.telephony.test'))
            ->assertSessionHas('success', 'Conexión correcta con Telnyx (saldo 12.50 USD).');
    }

    public function test_an_invalid_public_key_or_api_key_is_rejected(): void
    {
        Http::fake(['api.telnyx.com/*' => Http::response(['errors' => [['title' => 'Authentication failed']]], 401)]);
        $admin = User::factory()->admin()->create();
        $base = ['is_enabled' => true, 'provider' => 'telnyx', 'inbound_mode' => 'message', 'ring_seconds' => 20];

        $this->actingAs($admin)->put(route('settings.telephony.update'), $base + ['telnyx_api_key' => $this->apiKey, 'telnyx_public_key' => 'no-es-una-llave'])
            ->assertSessionHasErrors('telnyx_public_key');

        $this->actingAs($admin)->put(route('settings.telephony.update'), $base + ['telnyx_api_key' => $this->apiKey, 'telnyx_public_key' => $this->publicKey])
            ->assertSessionHasErrors('telnyx_api_key');

        $this->assertFalse(TelephonySetting::current()->hasCredentials('telnyx'));
    }

    public function test_the_provider_cannot_change_while_numbers_are_connected(): void
    {
        $this->configure();
        TelephonyNumber::create(['provider' => 'telnyx', 'provider_sid' => '1293384261075731499', 'phone_number' => '+15550002222']);

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('settings.telephony.update'), ['is_enabled' => true, 'provider' => 'twilio', 'inbound_mode' => 'message', 'ring_seconds' => 20])
            ->assertSessionHasErrors('provider');

        $this->assertSame('telnyx', TelephonySetting::current()->provider);
    }

    public function test_connecting_a_number_creates_the_texml_application_and_links_it(): void
    {
        $settings = $this->configure();
        Http::fake([
            'api.telnyx.com/v2/phone_numbers?*' => Http::response([
                'data' => [['id' => '1293384261075731499', 'phone_number' => '+15550002222', 'connection_id' => '777', 'connection_name' => 'Mi SIP', 'tags' => ['Tienda']]],
                'meta' => ['total_pages' => 1],
            ]),
            'api.telnyx.com/v2/texml_applications' => Http::response(['data' => ['id' => '555000111']], 201),
            'api.telnyx.com/v2/texml_applications/*' => Http::response(['data' => ['id' => '555000111']]),
            'api.telnyx.com/v2/phone_numbers/1293384261075731499' => Http::response(['data' => [
                'id' => '1293384261075731499', 'phone_number' => '+15550002222', 'connection_id' => '777', 'tags' => ['Tienda'],
            ]]),
        ]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->getJson(route('settings.telephony.available'))
            ->assertOk()
            ->assertJsonPath('numbers.0.sid', '1293384261075731499')
            ->assertJsonPath('numbers.0.in_use', true)
            ->assertJsonPath('numbers.0.voice_url', 'Mi SIP');

        $this->actingAs($admin)->post(route('settings.telephony.numbers.connect'), ['sid' => '1293384261075731499'])
            ->assertSessionHas('success');

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/texml_applications')
            && $r['voice_url'] === route('webhooks.voice', $settings->webhook_token)
            && $r['status_callback'] === route('webhooks.voice.status', $settings->webhook_token)
            && $r['voice_method'] === 'post');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/phone_numbers/1293384261075731499')
            && $r['connection_id'] === '555000111');

        $this->assertSame('555000111', TelephonySetting::current()->telnyx_texml_app_id);
        $number = TelephonyNumber::firstOrFail();
        $this->assertSame('telnyx', $number->provider);
        $this->assertSame('777', $number->previous_connection_id);

        // Desconectar lo devuelve a su conexión anterior.
        $this->actingAs($admin)->delete(route('settings.telephony.numbers.disconnect', $number))->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/phone_numbers/1293384261075731499')
            && $r['connection_id'] === '777');
        $this->assertSame(0, TelephonyNumber::count());
    }

    public function test_rotating_the_webhook_updates_the_texml_application_once(): void
    {
        $this->configure(['telnyx_texml_app_id' => '555000111']);
        TelephonyNumber::create(['provider' => 'telnyx', 'provider_sid' => '1', 'phone_number' => '+15550002222']);
        TelephonyNumber::create(['provider' => 'telnyx', 'provider_sid' => '2', 'phone_number' => '+15550003333']);
        Http::fake(['api.telnyx.com/v2/texml_applications/555000111' => Http::response(['data' => ['id' => '555000111']])]);

        $this->actingAs(User::factory()->admin()->create())->post(route('settings.telephony.rotate-webhook'))->assertSessionHas('success');

        $token = TelephonySetting::current()->webhook_token;
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && $r['voice_url'] === route('webhooks.voice', $token));
    }

    public function test_a_signed_telnyx_call_is_logged_and_answered_with_texml(): void
    {
        $this->configure();
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);

        $response = $this->telnyx('webhooks.voice', [
            'CallSid' => 'v3:KBnLO0ZK3DhKM5s7bE9VluaSmKsOchKht_fUYvxcp8ysbmzCCtpkmA', 'AccountSid' => 'acc-123',
            'From' => '+51911111111', 'To' => '+15550002222', 'CallStatus' => 'ringing', 'Direction' => 'inbound',
        ]);

        $response->assertOk()->assertHeader('Content-Type', 'text/xml; charset=UTF-8');
        $this->assertStringContainsString('<Response>', $response->getContent());
        $this->assertStringContainsString('<Number>+51900000001</Number>', $response->getContent());

        $call = Call::firstOrFail();
        $this->assertSame('telnyx', $call->provider);
        $this->assertSame('acc-123', $call->provider_account_sid);
        $this->assertSame($contact->id, $call->contact_id);
    }

    public function test_telnyx_webhooks_with_a_bad_or_old_signature_are_refused(): void
    {
        $this->configure();
        $params = ['CallSid' => 'v3:abc', 'From' => '+51911111111', 'To' => '+15550002222'];

        // Firmado con otra llave.
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->telnyx('webhooks.voice', $params, null, $other)->assertForbidden();
        // Firma vieja (más de 5 minutos): podría ser un aviso repetido.
        $this->telnyx('webhooks.voice', $params, time() - 600)->assertForbidden();
        // Sin firma, o con la firma de Twilio, no vale.
        $this->post(route('webhooks.voice', TelephonySetting::current()->webhook_token), $params, ['X-Twilio-Signature' => 'x'])->assertForbidden();

        $this->assertSame(0, Call::count());
    }

    public function test_dial_and_status_callbacks_from_telnyx_complete_the_call(): void
    {
        Queue::fake();
        $this->configure();
        $this->telnyx('webhooks.voice', ['CallSid' => 'v3:c1', 'AccountSid' => 'acc-123', 'From' => '+51922222222', 'To' => '+15550002222', 'CallStatus' => 'ringing']);

        $this->telnyx('webhooks.voice.dial', ['CallSid' => 'v3:c1', 'DialCallStatus' => 'completed', 'DialCallDuration' => '40'])->assertOk();
        $this->telnyx('webhooks.voice.status', ['CallSid' => 'v3:c1', 'CallStatus' => 'completed', 'CallDuration' => '45'])->assertNoContent();

        $call = Call::firstOrFail();
        $this->assertSame('answered', $call->outcome);
        $this->assertSame(40, $call->talk_seconds);
        $this->assertSame(45, $call->duration);
        Queue::assertPushed(FetchCallPriceJob::class);
    }

    public function test_the_price_of_a_telnyx_call_comes_from_its_texml_api(): void
    {
        $this->configure();
        $call = Call::create(['provider' => 'telnyx', 'provider_sid' => 'v3:c9', 'provider_account_sid' => 'acc-123', 'from' => '+51966666666', 'to' => '+15550002222', 'status' => 'completed', 'outcome' => 'answered', 'started_at' => now()]);
        Http::fake(['api.telnyx.com/v2/texml/Accounts/acc-123/Calls/*' => Http::response(['sid' => 'v3:c9', 'price' => '-0.0120', 'price_unit' => 'USD', 'duration' => '61'])]);

        (new FetchCallPriceJob($call->id))->handle();

        $call->refresh();
        $this->assertSame(0.012, $call->price);
        $this->assertSame(61, $call->duration);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/texml/Accounts/acc-123/Calls/v3%3Ac9') && $r->hasHeader('Authorization', 'Bearer '.$this->apiKey));
    }

    public function test_a_twilio_call_keeps_using_twilio_for_its_price_after_switching(): void
    {
        $this->configure(['account_sid' => 'AC'.str_repeat('f0', 16), 'auth_token' => 'token-secreto-de-twilio-123456']);
        $call = Call::create(['provider' => 'twilio', 'provider_sid' => 'CA9', 'from' => '+51966666666', 'to' => '+15550001111', 'status' => 'completed', 'outcome' => 'answered', 'started_at' => now()]);
        Http::fake(['api.twilio.com/*/Calls/CA9.json' => Http::response(['price' => '-0.02', 'price_unit' => 'USD'])]);

        (new FetchCallPriceJob($call->id))->handle();

        $this->assertSame(0.02, $call->fresh()->price);
    }

    public function test_the_provider_factory_returns_the_selected_client(): void
    {
        $this->configure();
        $this->assertInstanceOf(TelnyxClient::class, TelephonyProviders::make());
    }
}
