<?php

namespace Tests\Feature\Telephony;

use App\Jobs\FetchCallPriceJob;
use App\Models\Call;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\TelephonyNumber;
use App\Models\TelephonySetting;
use App\Models\User;
use App\Services\Telephony\TwilioClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class TelephonyTest extends TestCase
{
    use RefreshDatabase;

    // Se arman en tiempo de ejecución para que no parezcan credenciales reales en el repositorio.
    private string $SID;

    private const TOKEN = 'token-secreto-de-twilio-123456';

    private const PN = 'PN0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        $this->SID = 'AC'.str_repeat('f0', 16);
    }

    private function configure(array $overrides = []): TelephonySetting
    {
        $settings = TelephonySetting::current();
        $settings->update(array_merge([
            'is_enabled' => true,
            'account_sid' => $this->SID,
            'auth_token' => self::TOKEN,
            'inbound_mode' => 'forward',
            'forward_to' => '+51900000001',
        ], $overrides));

        return $settings->fresh();
    }

    /** Simula un aviso firmado por Twilio. */
    private function twilio(string $routeName, array $params, ?string $token = null)
    {
        $settings = TelephonySetting::current();
        $url = route($routeName, $settings->webhook_token);
        $signature = TwilioClient::signature($token ?? self::TOKEN, $url, $params);

        return $this->post($url, $params, ['X-Twilio-Signature' => $signature]);
    }

    public function test_the_signature_matches_twilios_documented_example(): void
    {
        $this->assertSame('0/KCTR6DLpKmkAf8muzZqo1nDgQ=', TwilioClient::signature('12345', 'https://mycompany.com/myapp.php?foo=1&bar=2', [
            'CallSid' => 'CA1234567890ABCDE', 'Caller' => '+12349013030', 'Digits' => '1234', 'From' => '+12349013030', 'To' => '+18005551212',
        ]));
    }

    public function test_the_module_is_off_by_default_and_hidden_from_the_menu(): void
    {
        $this->assertFalse(TelephonySetting::current()->is_enabled);

        $agent = User::factory()->role('Asesor')->create();
        $this->actingAs($agent)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.abilities', fn ($a) => ! collect($a)->contains('calls')));
        $this->actingAs($agent)->get(route('calls.index'))->assertNotFound();

        $this->configure();
        $this->actingAs($agent)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.abilities', fn ($a) => collect($a)->contains('calls')));
    }

    public function test_only_the_superadmin_configures_telephony(): void
    {
        $this->actingAs(User::factory()->administrator()->create())
            ->get(route('settings.telephony.edit'))->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('settings.telephony.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Settings/Telephony')
                ->where('settings.is_enabled', false)
                ->where('settings.has_credentials', false));
    }

    public function test_saving_credentials_checks_them_with_twilio_and_keeps_the_token_encrypted(): void
    {
        Http::fake([
            'api.twilio.com/2010-04-01/Accounts/'.$this->SID.'.json' => Http::response(['friendly_name' => 'Mi tienda', 'type' => 'Full']),
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('settings.telephony.update'), [
                'is_enabled' => true,
                'provider' => 'twilio',
                'account_sid' => $this->SID,
                'auth_token' => self::TOKEN,
                'inbound_mode' => 'forward',
                'forward_to' => '+51900000001',
                'ring_seconds' => 20,
            ])
            ->assertSessionHasNoErrors();

        $settings = TelephonySetting::current();
        $this->assertTrue($settings->is_enabled);
        $this->assertSame('Mi tienda', $settings->account_name);
        $this->assertSame(self::TOKEN, $settings->auth_token);
        $this->assertNotSame(self::TOKEN, \DB::table('telephony_settings')->value('auth_token'));
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode($this->SID.':'.self::TOKEN)));
    }

    public function test_wrong_credentials_are_rejected(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['message' => 'Authenticate'], 401)]);

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('settings.telephony.update'), [
                'is_enabled' => true,
                'provider' => 'twilio',
                'account_sid' => $this->SID,
                'auth_token' => 'token-equivocado-1234567',
                'inbound_mode' => 'message',
                'ring_seconds' => 20,
            ])
            ->assertSessionHasErrors('auth_token');

        $this->assertFalse(TelephonySetting::current()->hasCredentials());
    }

    public function test_connecting_a_number_points_its_voice_url_to_the_crm_and_disconnecting_restores_it(): void
    {
        $settings = $this->configure();
        Http::fake([
            'api.twilio.com/2010-04-01/Accounts/'.$this->SID.'/IncomingPhoneNumbers.json*' => Http::response(['incoming_phone_numbers' => [
                ['sid' => self::PN, 'phone_number' => '+15550001111', 'friendly_name' => 'Tienda', 'voice_url' => 'https://demo.twilio.com/welcome/voice/', 'capabilities' => ['voice' => true]],
            ], 'next_page_uri' => null]),
            'api.twilio.com/2010-04-01/Accounts/'.$this->SID.'/IncomingPhoneNumbers/'.self::PN.'.json' => Http::response([
                'sid' => self::PN, 'phone_number' => '+15550001111', 'friendly_name' => 'Tienda',
                'voice_url' => 'https://demo.twilio.com/welcome/voice/', 'voice_method' => 'GET', 'status_callback' => '',
            ]),
        ]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->getJson(route('settings.telephony.available'))
            ->assertOk()
            ->assertJsonPath('numbers.0.phone_number', '+15550001111')
            ->assertJsonPath('numbers.0.connected', false)
            ->assertJsonPath('numbers.0.in_use', true);

        $this->actingAs($admin)->post(route('settings.telephony.numbers.connect'), ['sid' => self::PN])
            ->assertSessionHas('success');

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST'
            && $r['VoiceUrl'] === route('webhooks.voice', $settings->webhook_token)
            && $r['StatusCallback'] === route('webhooks.voice.status', $settings->webhook_token)
            && $r['VoiceMethod'] === 'POST');

        $number = TelephonyNumber::firstOrFail();
        $this->assertSame('+15550001111', $number->phone_number);
        $this->assertSame('https://demo.twilio.com/welcome/voice/', $number->previous_voice_url);

        $this->actingAs($admin)->delete(route('settings.telephony.numbers.disconnect', $number))
            ->assertSessionHas('success');

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST'
            && $r['VoiceUrl'] === 'https://demo.twilio.com/welcome/voice/' && $r['VoiceMethod'] === 'GET');
        $this->assertSame(0, TelephonyNumber::count());
    }

    public function test_webhooks_with_a_bad_signature_or_token_are_refused(): void
    {
        $settings = $this->configure();
        $params = ['CallSid' => 'CA1', 'From' => '+51911111111', 'To' => '+15550001111', 'CallStatus' => 'ringing'];

        $this->post(route('webhooks.voice', 'otro-token'), $params)->assertNotFound();
        $this->post(route('webhooks.voice', $settings->webhook_token), $params, ['X-Twilio-Signature' => 'falsa'])->assertForbidden();
        $this->twilio('webhooks.voice', $params, 'otro-auth-token')->assertForbidden();

        $this->assertSame(0, Call::count());
    }

    public function test_an_incoming_call_is_logged_linked_to_the_contact_and_forwarded(): void
    {
        $this->configure(['greeting' => 'Hola, gracias por llamar.']);
        $number = TelephonyNumber::create(['provider_sid' => self::PN, 'phone_number' => '+15550001111']);
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);

        $response = $this->twilio('webhooks.voice', [
            'CallSid' => 'CA100', 'From' => '+51911111111', 'To' => '+15550001111',
            'CallStatus' => 'ringing', 'Direction' => 'inbound', 'FromCity' => 'LIMA', 'FromCountry' => 'PE',
        ]);

        $response->assertOk()->assertHeader('Content-Type', 'text/xml; charset=UTF-8');
        $xml = $response->getContent();
        $this->assertStringContainsString('<Say language="es-MX">Hola, gracias por llamar.</Say>', $xml);
        $this->assertStringContainsString('<Number>+51900000001</Number>', $xml);
        $this->assertStringContainsString('callerId="+51911111111"', $xml);
        $this->assertStringContainsString('action="'.e(route('webhooks.voice.dial', ['token' => TelephonySetting::current()->webhook_token, 'stage' => 'forward'])).'"', $xml);

        $call = Call::firstOrFail();
        $this->assertSame('inbound', $call->direction);
        $this->assertSame($contact->id, $call->contact_id);
        $this->assertSame($number->id, $call->telephony_number_id);
        $this->assertSame('in_progress', $call->outcome);
        $this->assertSame('LIMA', $call->caller_city);
    }

    public function test_an_answered_forward_and_the_final_status_complete_the_call(): void
    {
        Queue::fake();
        $this->configure();
        $this->twilio('webhooks.voice', ['CallSid' => 'CA200', 'From' => '+51922222222', 'To' => '+15550001111', 'CallStatus' => 'ringing']);

        $this->twilio('webhooks.voice.dial', ['CallSid' => 'CA200', 'DialCallStatus' => 'completed', 'DialCallDuration' => '75'])
            ->assertOk()->assertSee('<Hangup/>', false);
        $this->twilio('webhooks.voice.status', ['CallSid' => 'CA200', 'CallStatus' => 'completed', 'CallDuration' => '82'])
            ->assertNoContent();

        $call = Call::firstOrFail();
        $this->assertSame('answered', $call->outcome);
        $this->assertSame(75, $call->talk_seconds);
        $this->assertSame(82, $call->duration);
        $this->assertNotNull($call->ended_at);
        Queue::assertPushed(FetchCallPriceJob::class, fn ($job) => $job->callId === $call->id);
    }

    public function test_an_unanswered_forward_plays_the_unavailable_message_and_counts_as_missed(): void
    {
        Queue::fake();
        $this->configure(['unavailable_message' => 'Ahora no podemos, escríbenos por WhatsApp.']);
        $this->twilio('webhooks.voice', ['CallSid' => 'CA300', 'From' => '+51933333333', 'To' => '+15550001111', 'CallStatus' => 'ringing']);

        $this->twilio('webhooks.voice.dial', ['CallSid' => 'CA300', 'DialCallStatus' => 'no-answer', 'DialCallDuration' => '0'])
            ->assertOk()->assertSee('Ahora no podemos, escríbenos por WhatsApp.', false);
        $this->twilio('webhooks.voice.status', ['CallSid' => 'CA300', 'CallStatus' => 'completed', 'CallDuration' => '31']);

        $this->assertSame('missed', Call::firstOrFail()->outcome);
    }

    public function test_message_mode_answers_with_the_message_and_logs_a_missed_call(): void
    {
        $this->configure(['inbound_mode' => 'message', 'forward_to' => null]);

        $response = $this->twilio('webhooks.voice', ['CallSid' => 'CA400', 'From' => '+51944444444', 'To' => '+15550001111', 'CallStatus' => 'ringing']);

        $response->assertOk()->assertSee(TelephonySetting::DEFAULT_UNAVAILABLE, false)->assertSee('<Hangup/>', false);
        $this->assertStringNotContainsString('<Dial', $response->getContent());
        $this->assertSame('missed', Call::firstOrFail()->outcome);
    }

    public function test_a_disabled_module_does_not_log_calls(): void
    {
        $this->configure(['is_enabled' => false]);

        $this->twilio('webhooks.voice', ['CallSid' => 'CA500', 'From' => '+51955555555', 'To' => '+15550001111'])
            ->assertOk()->assertSee('<Hangup/>', false);

        $this->assertSame(0, Call::count());
    }

    public function test_the_price_is_fetched_from_twilio_after_the_call(): void
    {
        $this->configure();
        $call = Call::create(['provider_sid' => 'CA600', 'from' => '+51966666666', 'to' => '+15550001111', 'status' => 'completed', 'outcome' => 'answered', 'started_at' => now()]);
        Http::fake(['api.twilio.com/*/Calls/CA600.json' => Http::response(['price' => '-0.01700', 'price_unit' => 'USD', 'duration' => '120'])]);

        (new FetchCallPriceJob($call->id))->handle();

        $call->refresh();
        $this->assertSame(0.017, $call->price);
        $this->assertSame('USD', $call->price_unit);
        $this->assertSame(120, $call->duration);
    }

    public function test_the_calls_page_lists_calls_with_metrics_and_filters(): void
    {
        $this->configure();
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);
        $chat = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
        Call::create(['provider_sid' => 'CA1', 'contact_id' => $contact->id, 'from' => '+51911111111', 'to' => '+15550001111', 'status' => 'completed', 'outcome' => 'answered', 'talk_seconds' => 60, 'duration' => 70, 'price' => 0.02, 'price_unit' => 'USD', 'started_at' => now()]);
        Call::create(['provider_sid' => 'CA2', 'from' => '+51988888888', 'to' => '+15550001111', 'status' => 'completed', 'outcome' => 'missed', 'started_at' => now()]);

        $this->actingAs(User::factory()->administrator()->create())
            ->get(route('calls.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Calls/Index')
                ->has('calls.data', 2)
                ->where('stats.today', 2)
                ->where('stats.missed_today', 1)
                ->where('stats.answer_rate', 50)
                ->where('stats.avg_talk', 60)
                ->where('stats.cost_month', 0.02));

        $this->actingAs(User::factory()->administrator()->create())
            ->get(route('calls.index', ['outcome' => 'answered']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('calls.data', 1)
                ->where('calls.data.0.contact_name', 'Rosa')
                ->where('calls.data.0.conversation_id', $chat->id));
    }
}
