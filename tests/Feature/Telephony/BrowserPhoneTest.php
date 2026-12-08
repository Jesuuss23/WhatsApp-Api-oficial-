<?php

namespace Tests\Feature\Telephony;

use App\Models\Call;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\TelephonyAgent;
use App\Models\TelephonyNumber;
use App\Models\TelephonySetting;
use App\Models\User;
use App\Services\Telephony\TwilioClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class BrowserPhoneTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-secreto-de-twilio-123456';

    private string $SID;

    protected function setUp(): void
    {
        parent::setUp();
        // Se arma en tiempo de ejecución para que no parezca una credencial real.
        $this->SID = 'AC'.str_repeat('f0', 16);
    }

    private function configure(array $overrides = []): TelephonySetting
    {
        TelephonySetting::current()->update(array_merge([
            'is_enabled' => true,
            'provider' => 'twilio',
            'account_sid' => $this->SID,
            'auth_token' => self::TOKEN,
            'inbound_mode' => 'browser',
            'forward_to' => null,
            'ring_seconds' => 20,
        ], $overrides));

        return TelephonySetting::current();
    }

    private function agent(bool $available = true, bool $online = true): User
    {
        $user = User::factory()->role('Asesor')->create();
        TelephonyAgent::for($user)->update([
            'is_available' => $available,
            'last_seen_at' => $online ? now() : now()->subMinutes(10),
        ]);

        return $user;
    }

    private function twilio(string $url, array $params)
    {
        return $this->post($url, $params, ['X-Twilio-Signature' => TwilioClient::signature(self::TOKEN, $url, $params)]);
    }

    private function voiceUrl(string $name, array $query = []): string
    {
        return route($name, ['token' => TelephonySetting::current()->webhook_token] + $query);
    }

    public function test_the_web_phone_is_shared_only_in_browser_mode(): void
    {
        $agent = User::factory()->role('Asesor')->create();
        $this->configure(['inbound_mode' => 'forward', 'forward_to' => '+51900000001']);
        $this->actingAs($agent)->get(route('dashboard'))->assertInertia(fn (AssertableInertia $p) => $p->where('telephony', null));
        $this->actingAs($agent)->getJson(route('phone.token'))->assertNotFound();

        $this->configure();
        $this->actingAs($agent)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('telephony.browser', true)->where('telephony.provider', 'twilio'));
    }

    public function test_twilio_token_creates_the_api_key_once_and_is_a_valid_jwt(): void
    {
        $this->configure();
        Http::fake(['api.twilio.com/*/Keys.json' => Http::response(['sid' => 'SK'.str_repeat('a1', 16), 'secret' => 'secreto-de-la-api-key'], 201)]);
        $user = User::factory()->role('Asesor')->create();

        $first = $this->actingAs($user)->getJson(route('phone.token'))->assertOk()->json();
        $this->actingAs($user)->getJson(route('phone.token'))->assertOk();

        Http::assertSentCount(1);
        $this->assertSame('agent_'.$user->id, $first['identity']);
        $this->assertSame('twilio', $first['provider']);

        [$h, $p, $sig] = explode('.', $first['token']);
        $decode = fn ($x) => json_decode(base64_decode(strtr($x, '-_', '+/')), true);
        $this->assertSame('twilio-fpa;v=1', $decode($h)['cty']);
        $payload = $decode($p);
        $this->assertSame($this->SID, $payload['sub']);
        $this->assertSame('agent_'.$user->id, $payload['grants']['identity']);
        $this->assertTrue($payload['grants']['voice']['incoming']['allow']);
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "$h.$p", 'secreto-de-la-api-key', true)), '+/', '-_'), '=');
        $this->assertSame($expected, $sig);
        $this->assertNotSame('secreto-de-la-api-key', \DB::table('telephony_settings')->value('twilio_api_key_secret'));
    }

    public function test_presence_marks_the_agent_available(): void
    {
        $this->configure();
        $user = User::factory()->role('Asesor')->create();

        $this->actingAs($user)->postJson(route('phone.presence'), ['available' => true])
            ->assertOk()->assertJson(['available' => true, 'online' => 1]);
        $this->assertTrue(TelephonyAgent::reachable()->where('user_id', $user->id)->exists());

        $this->actingAs($user)->postJson(route('phone.presence'), ['available' => false])->assertJson(['available' => false, 'online' => 0]);
    }

    public function test_an_incoming_call_rings_every_available_agent_at_once(): void
    {
        $this->configure();
        $a = $this->agent();
        $b = $this->agent();
        $busy = $this->agent(available: false);
        $closed = $this->agent(online: false);

        $xml = $this->twilio($this->voiceUrl('webhooks.voice'), ['CallSid' => 'CA1', 'From' => '+51911111111', 'To' => '+15550001111', 'CallStatus' => 'ringing'])
            ->assertOk()->getContent();

        $this->assertStringContainsString('<Client>agent_'.$a->id.'</Client>', $xml);
        $this->assertStringContainsString('<Client>agent_'.$b->id.'</Client>', $xml);
        $this->assertStringNotContainsString('agent_'.$busy->id.'<', $xml);
        $this->assertStringNotContainsString('agent_'.$closed->id.'<', $xml);
        $this->assertStringContainsString('stage=agents', $xml);
        $this->assertStringContainsString('callerId="+51911111111"', $xml);
    }

    public function test_without_agents_it_falls_back_to_the_mobile_or_the_message(): void
    {
        $this->configure(['forward_to' => '+51900000001']);
        $xml = $this->twilio($this->voiceUrl('webhooks.voice'), ['CallSid' => 'CA2', 'From' => '+51922222222', 'To' => '+15550001111'])->getContent();
        $this->assertStringContainsString('<Number>+51900000001</Number>', $xml);

        $this->configure(['forward_to' => null]);
        $xml = $this->twilio($this->voiceUrl('webhooks.voice'), ['CallSid' => 'CA3', 'From' => '+51933333333', 'To' => '+15550001111'])->getContent();
        $this->assertStringContainsString(TelephonySetting::DEFAULT_UNAVAILABLE, $xml);
        $this->assertSame('missed', Call::where('provider_sid', 'CA3')->value('outcome'));
    }

    public function test_if_no_agent_answers_the_call_goes_to_the_mobile(): void
    {
        $this->configure(['forward_to' => '+51900000001']);
        $this->agent();
        $this->twilio($this->voiceUrl('webhooks.voice'), ['CallSid' => 'CA4', 'From' => '+51944444444', 'To' => '+15550001111']);

        $xml = $this->twilio($this->voiceUrl('webhooks.voice.dial', ['stage' => 'agents']), ['CallSid' => 'CA4', 'DialCallStatus' => 'no-answer'])
            ->assertOk()->getContent();

        $this->assertStringContainsString('<Number>+51900000001</Number>', $xml);
        $this->assertStringContainsString('stage=forward', $xml);
        $this->assertSame('in_progress', Call::where('provider_sid', 'CA4')->value('outcome'));
    }

    public function test_the_agent_who_answers_is_recorded_and_sees_who_is_calling(): void
    {
        $this->configure();
        $user = $this->agent();
        $contact = Contact::create(['whatsapp_id' => '51955555555', 'nombre_whatsapp' => 'Rosa']);
        $chat = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
        $this->twilio($this->voiceUrl('webhooks.voice'), ['CallSid' => 'CA5', 'From' => '+51955555555', 'To' => '+15550001111']);
        $call = Call::firstOrFail();

        $this->actingAs($user)->getJson(route('phone.lookup', ['from' => '+51955555555']))
            ->assertOk()
            ->assertJson(['call_id' => $call->id, 'name' => 'Rosa', 'contact_id' => $contact->id]);

        $this->actingAs($user)->postJson(route('phone.answered', $call))->assertOk();
        $this->twilio($this->voiceUrl('webhooks.voice.dial', ['stage' => 'agents']), ['CallSid' => 'CA5', 'DialCallStatus' => 'completed', 'DialCallDuration' => '30']);

        $call->refresh();
        $this->assertSame($user->id, $call->user_id);
        $this->assertSame('answered', $call->outcome);
        $this->assertSame(30, $call->talk_seconds);
        $this->assertNotNull($chat);
    }

    public function test_an_outbound_call_rings_the_agent_first_and_then_dials_the_customer(): void
    {
        $this->configure();
        $line = TelephonyNumber::create(['provider_sid' => 'PN1', 'phone_number' => '+15550001111']);
        $contact = Contact::create(['whatsapp_id' => '51966666666', 'nombre_whatsapp' => 'Luis']);
        $user = $this->agent();
        Http::fake(['api.twilio.com/*/Calls.json' => Http::response(['sid' => 'CA_OUT'], 201)]);

        $res = $this->actingAs($user)->postJson(route('phone.dial'), ['number' => '51966666666'])->assertOk()->json();

        $call = Call::findOrFail($res['call_id']);
        $this->assertSame('CA_OUT', $call->provider_sid);
        $this->assertSame('outbound', $call->direction);
        $this->assertSame('+51966666666', $call->to);
        $this->assertSame($contact->id, $call->contact_id);
        $this->assertSame($user->id, $call->user_id);
        $this->assertSame($line->id, $call->telephony_number_id);
        Http::assertSent(fn (HttpRequest $r) => $r['To'] === 'client:agent_'.$user->id && $r['From'] === '+15550001111'
            && str_contains($r['Url'], '/bridge?call='.$call->id));

        // El agente contestó: se marca al cliente con el número del negocio.
        $xml = $this->twilio($this->voiceUrl('webhooks.voice.bridge', ['call' => $call->id]), ['CallSid' => 'CA_OUT'])->assertOk()->getContent();
        $this->assertStringContainsString('<Number>+51966666666</Number>', $xml);
        $this->assertStringContainsString('callerId="+15550001111"', $xml);

        // El cliente no contestó: el agente escucha el aviso (no el mensaje para clientes).
        $xml = $this->twilio($this->voiceUrl('webhooks.voice.dial', ['stage' => 'outbound']), ['CallSid' => 'CA_OUT', 'DialCallStatus' => 'no-answer'])->getContent();
        $this->assertStringContainsString('El cliente no contestó.', $xml);
        $this->assertSame('missed', $call->fresh()->outcome);
    }

    public function test_dialing_requires_a_valid_number_and_a_connected_line(): void
    {
        $this->configure();
        $user = $this->agent();

        $this->actingAs($user)->postJson(route('phone.dial'), ['number' => '123'])->assertStatus(422);
        $this->actingAs($user)->postJson(route('phone.dial'), ['number' => '+51966666666'])
            ->assertStatus(422)->assertJson(['message' => 'No hay ningún número conectado para llamar.']);
    }

    public function test_telnyx_agents_get_a_sip_credential_and_are_dialed_by_sip_uri(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->configure([
            'provider' => 'telnyx',
            'telnyx_api_key' => 'KEY'.str_repeat('0A', 20),
            'telnyx_public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'telnyx_texml_app_id' => '555',
        ]);
        Http::fake([
            'api.telnyx.com/v2/credential_connections' => Http::response(['data' => ['id' => 'cc-1']], 201),
            'api.telnyx.com/v2/telephony_credentials' => Http::response(['data' => ['id' => 'cred-1', 'sip_username' => 'gencredABC']], 201),
            'api.telnyx.com/v2/telephony_credentials/cred-1/token' => Http::response('jwt-de-telnyx', 201, ['Content-Type' => 'text/plain']),
            'api.telnyx.com/v2/texml/calls/555' => Http::response(['call_sid' => 'v3:out'], 200),
        ]);
        $user = User::factory()->role('Asesor')->create();

        $this->actingAs($user)->getJson(route('phone.token'))
            ->assertOk()->assertJson(['token' => 'jwt-de-telnyx', 'identity' => 'gencredABC', 'provider' => 'telnyx']);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/credential_connections') && $r['sip_uri_calling_preference'] === 'internal');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/telephony_credentials') && $r['connection_id'] === 'cc-1');
        $this->assertSame('cc-1', TelephonySetting::current()->telnyx_credential_connection_id);

        TelephonyAgent::for($user)->update(['is_available' => true, 'last_seen_at' => now()]);
        $url = $this->voiceUrl('webhooks.voice');
        $body = http_build_query(['CallSid' => 'v3:in', 'From' => '+51911111111', 'To' => '+15550002222']);
        $ts = time();
        $xml = $this->call('POST', $url, ['CallSid' => 'v3:in', 'From' => '+51911111111', 'To' => '+15550002222'], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_TELNYX_SIGNATURE_ED25519' => base64_encode(sodium_crypto_sign_detached($ts.'|'.$body, sodium_crypto_sign_secretkey($pair))),
            'HTTP_TELNYX_TIMESTAMP' => (string) $ts,
        ], $body)->assertOk()->getContent();
        $this->assertStringContainsString('<Sip>sip:gencredABC@sip.telnyx.com</Sip>', $xml);

        // Saliente con Telnyx: se crea la llamada con la aplicación TeXML hacia el SIP del agente.
        TelephonyNumber::create(['provider' => 'telnyx', 'provider_sid' => '1', 'phone_number' => '+15550002222']);
        $this->actingAs($user)->postJson(route('phone.dial'), ['number' => '+51977777777'])->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/texml/calls/555')
            && $r['To'] === 'sip:gencredABC@sip.telnyx.com' && $r['From'] === '+15550002222');
        $this->assertSame('v3:out', Call::where('direction', 'outbound')->value('provider_sid'));
    }

    public function test_a_status_for_an_unknown_inbound_call_still_logs_it(): void
    {
        $this->configure();

        $this->twilio($this->voiceUrl('webhooks.voice.status'), ['CallSid' => 'CA_X', 'From' => '+51988888888', 'To' => '+15550001111', 'CallStatus' => 'completed', 'CallDuration' => '5', 'Direction' => 'inbound'])
            ->assertNoContent();

        $call = Call::where('provider_sid', 'CA_X')->firstOrFail();
        $this->assertSame('missed', $call->outcome);
        $this->assertSame(5, $call->duration);
    }
}
