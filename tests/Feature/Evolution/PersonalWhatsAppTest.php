<?php

namespace Tests\Feature\Evolution;

use App\Models\EvolutionSetting;
use App\Models\EvolutionWebhookEvent;
use App\Models\PersonalAccount;
use App\Models\User;
use App\Notifications\SystemAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * WhatsApp personal por QR (Evolution API v2.3.7), fase 1: vincular números.
 */
class PersonalWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private ?int $failStatus = null;

    private string $state = 'connecting';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn (Request $r) => match (true) {
            $this->failStatus !== null => Http::response(['status' => $this->failStatus, 'error' => 'Bad', 'response' => ['message' => ['falló']]], $this->failStatus),
            str_ends_with($r->url(), '/instance/create') => Http::response([
                'instance' => ['instanceName' => $r['instanceName'], 'instanceId' => 'uuid-1', 'status' => 'connecting'],
                'hash' => 'TOKEN-INSTANCIA-1',
                'qrcode' => ['pairingCode' => 'ABCD1234', 'code' => '2@xyz', 'base64' => 'data:image/png;base64,QR1', 'count' => 1],
            ], 201),
            str_contains($r->url(), '/instance/connect/') => $this->state === 'open'
                ? Http::response(['instance' => ['instanceName' => 'x', 'state' => 'open']])
                : Http::response(['pairingCode' => null, 'code' => '2@abc', 'base64' => 'data:image/png;base64,QR2', 'count' => 2]),
            str_contains($r->url(), '/instance/connectionState/') => Http::response(['instance' => ['instanceName' => 'x', 'state' => $this->state]]),
            str_contains($r->url(), '/instance/fetchInstances') => Http::response([['name' => 'a'], ['name' => 'b']]),
            default => Http::response(['status' => 'SUCCESS', 'error' => false]),
        });
        EvolutionSetting::create(['base_url' => 'https://evo.test', 'api_key' => 'GLOBAL-KEY']);
        $this->admin = User::factory()->admin()->create();
    }

    private function link(User $user, string $name = 'Celular de ventas'): PersonalAccount
    {
        $this->actingAs($user)->post(route('personal-whatsapp.store'), ['name' => $name, 'accepted_risk' => true])->assertSessionHasNoErrors()->assertSessionHas('success');

        return PersonalAccount::latest('id')->first();
    }

    private function webhook(PersonalAccount $account, string $event, mixed $data, ?string $token = null)
    {
        return $this->postJson(route('webhooks.evolution', $token ?? $account->webhook_token), [
            'event' => $event, 'instance' => $account->instance_name, 'data' => $data, 'date_time' => now()->toIso8601String(),
        ], ['x-crm-token' => $token ?? $account->webhook_token]);
    }

    public function test_linking_requires_accepting_the_warning_and_creates_the_instance_with_its_own_webhook(): void
    {
        $asesor = User::factory()->role('Asesor')->create();
        $this->actingAs($asesor)->post(route('personal-whatsapp.store'), ['name' => 'Mi celular'])->assertSessionHasErrors('accepted_risk');
        $this->assertSame(0, PersonalAccount::count());

        $account = $this->link($asesor);
        $this->assertSame($asesor->id, $account->user_id);
        $this->assertSame('pending_qr', $account->status);
        $this->assertSame('TOKEN-INSTANCIA-1', $account->instance_token);
        $this->assertNotSame('TOKEN-INSTANCIA-1', \DB::table('personal_accounts')->value('instance_token'), 'el token se guarda cifrado');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/instance/create')
            && $r->hasHeader('apikey', 'GLOBAL-KEY')
            && $r['integration'] === 'WHATSAPP-BAILEYS' && $r['qrcode'] === true && $r['instanceName'] === $account->instance_name
            && $r['webhook']['enabled'] === true && $r['webhook']['url'] === route('webhooks.evolution', $account->webhook_token)
            && $r['webhook']['headers']['x-crm-token'] === $account->webhook_token
            && in_array('CONNECTION_UPDATE', $r['webhook']['events'], true));

        // El primer QR llega en la respuesta de crear: no hace falta pedirlo otra vez.
        $this->actingAs($asesor)->getJson(route('personal-whatsapp.qr', $account))->assertOk()
            ->assertJson(['status' => 'pending_qr', 'qr' => 'data:image/png;base64,QR1', 'pairing_code' => 'ABCD1234']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/instance/connect/'));
    }

    public function test_qr_is_renewed_by_webhook_and_by_asking_evolution_when_it_expires(): void
    {
        $account = $this->link($this->admin);

        $this->webhook($account, 'qrcode.updated', ['qrcode' => ['instance' => $account->instance_name, 'code' => '2@n', 'base64' => 'data:image/png;base64,QRW']])->assertOk();
        $this->getJson(route('personal-whatsapp.qr', $account))->assertJson(['qr' => 'data:image/png;base64,QRW']);
        $this->assertArrayNotHasKey('base64', EvolutionWebhookEvent::sole()->payload['data']['qrcode'], 'el QR no se guarda en el registro');

        \Cache::forget('evolution-qr:'.$account->id);
        $this->getJson(route('personal-whatsapp.qr', $account))->assertJson(['qr' => 'data:image/png;base64,QR2']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/instance/connect/'.$account->instance_name) && $r->hasHeader('apikey', 'TOKEN-INSTANCIA-1'));
    }

    public function test_connection_updates_mark_the_number_connected_and_alert_when_it_drops(): void
    {
        Notification::fake();
        $account = $this->link($this->admin);

        $this->webhook($account, 'connection.update', ['instance' => $account->instance_name, 'state' => 'open', 'statusReason' => 200,
            'wuid' => '51987654321@s.whatsapp.net', 'profileName' => 'Max', 'profilePictureUrl' => 'https://pps.whatsapp.net/x.jpg'])->assertOk();
        $account->refresh();
        $this->assertSame('connected', $account->status);
        $this->assertSame('51987654321', $account->phone);
        $this->assertSame('Max', $account->profile_name);
        $this->getJson(route('personal-whatsapp.qr', $account))->assertJson(['status' => 'connected', 'qr' => null]);

        // Corte pasajero: Evolution reconecta solo, no se marca ni se avisa.
        $this->webhook($account, 'connection.update', ['state' => 'close', 'statusReason' => 428]);
        $this->assertSame('connected', $account->fresh()->status);
        Notification::assertNothingSent();

        $this->webhook($account, 'connection.update', ['state' => 'close', 'statusReason' => 401]);
        $account->refresh();
        $this->assertSame('disconnected', $account->status);
        $this->assertStringContainsString('teléfono', $account->disconnect_reason);
        Notification::assertSentTo($this->admin, SystemAlert::class);

        $this->webhook($account, 'connection.update', ['state' => 'close', 'statusReason' => 403]);
        $this->assertSame('blocked', $account->fresh()->status);
    }

    public function test_webhook_rejects_unknown_tokens_and_other_instances(): void
    {
        $account = $this->link($this->admin);

        $this->webhook($account, 'connection.update', ['state' => 'open'], str_repeat('x', 48))->assertNotFound();
        $this->postJson(route('webhooks.evolution', $account->webhook_token), ['event' => 'connection.update', 'instance' => $account->instance_name, 'data' => ['state' => 'open']], ['x-crm-token' => 'otro'])->assertNotFound();
        $this->postJson(route('webhooks.evolution', $account->webhook_token), ['event' => 'connection.update', 'instance' => 'otra-instancia', 'data' => ['state' => 'open']])->assertOk();

        $this->assertSame('pending_qr', $account->fresh()->status);
        $this->assertSame(0, EvolutionWebhookEvent::count());
    }

    public function test_each_number_is_only_used_by_its_owner_and_the_users_they_allow(): void
    {
        $owner = User::factory()->role('Asesor')->create();
        $helper = User::factory()->role('Asesor')->create();
        $other = User::factory()->role('Supervisor')->create();
        $account = $this->link($owner);

        $this->actingAs($other)->get(route('personal-whatsapp.index'))->assertOk()->assertInertia(fn ($p) => $p->has('accounts', 0)->where('server', null));
        $this->actingAs($other)->getJson(route('personal-whatsapp.qr', $account))->assertForbidden();
        $this->actingAs($helper)->put(route('personal-whatsapp.update', $account), ['name' => 'x', 'min_delay_seconds' => 4, 'max_delay_seconds' => 12, 'daily_limit' => 100])->assertForbidden();

        $this->actingAs($owner)->put(route('personal-whatsapp.update', $account), ['name' => 'Ventas', 'min_delay_seconds' => 5, 'max_delay_seconds' => 15, 'daily_limit' => 80, 'user_ids' => [$helper->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame(15, $account->fresh()->max_delay_seconds);

        $this->actingAs($helper)->get(route('personal-whatsapp.index'))->assertInertia(fn ($p) => $p->has('accounts', 1)->where('accounts.0.can_manage', false));
        $this->actingAs($helper)->delete(route('personal-whatsapp.destroy', $account))->assertForbidden();
        // El administrador solo ve que el número existe y su estado: ni chats, ni envíos, ni ajustes.
        $this->actingAs($this->admin)->get(route('personal-whatsapp.index'))->assertInertia(fn ($p) => $p->component('PersonalWhatsApp/Index')
            ->has('accounts', 1)->where('accounts.0.can_manage', false)->where('accounts.0.can_use', false)->where('accounts.0.restricted', true)
            ->where('accounts.0.recent', [])->missing('accounts.0.chats_count')
            ->where('server.base_url', 'https://evo.test')->missing('accounts.0.instance_token'));
        $this->actingAs($this->admin)->getJson(route('personal-whatsapp.qr', $account))->assertForbidden();
        $this->actingAs($this->admin)->post(route('personal-whatsapp.test', $account), ['to' => '51911111111', 'text' => 'x'])->assertForbidden();
        $this->actingAs($this->admin)->getJson(route('personal-whatsapp.chats', $account))->assertForbidden();
        $this->actingAs($this->admin)->put(route('personal-whatsapp.update', $account), ['name' => 'x', 'min_delay_seconds' => 4, 'max_delay_seconds' => 12, 'daily_limit' => 100, 'user_ids' => [$this->admin->id]])->assertForbidden();
        $this->assertFalse($account->fresh()->canUse($this->admin));

        $this->actingAs($owner)->put(route('personal-whatsapp.update', $account), ['name' => 'V', 'min_delay_seconds' => 10, 'max_delay_seconds' => 5, 'daily_limit' => 80])
            ->assertSessionHasErrors('max_delay_seconds');
        $this->actingAs(User::factory()->role('Repartidor')->create())->get(route('personal-whatsapp.index'))->assertForbidden();

        // Aun así el superadministrador puede desconectarlo (por ejemplo, si la persona deja la empresa).
        $this->actingAs($this->admin)->post(route('personal-whatsapp.logout', $account))->assertSessionHas('success');
        $this->assertSame('disconnected', $account->fresh()->status);
    }

    public function test_refresh_logout_and_delete_talk_to_evolution(): void
    {
        $account = $this->link($this->admin);

        $this->state = 'open';
        $this->post(route('personal-whatsapp.refresh', $account))->assertSessionHas('success');
        $this->assertSame('connected', $account->fresh()->status);

        $this->post(route('personal-whatsapp.logout', $account))->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/instance/logout/'.$account->instance_name));
        $this->assertSame('disconnected', $account->fresh()->status);

        $this->delete(route('personal-whatsapp.destroy', $account))->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/instance/delete/'.$account->instance_name) && $r->hasHeader('apikey', 'GLOBAL-KEY'));
        $this->assertSame(0, PersonalAccount::count());
    }

    public function test_server_settings_are_admin_only_and_errors_are_explained(): void
    {
        $this->actingAs(User::factory()->role('Supervisor')->create())->put(route('personal-whatsapp.server'), ['base_url' => 'https://x.test'])->assertForbidden();

        $this->actingAs($this->admin)->put(route('personal-whatsapp.server'), ['base_url' => 'https://evo2.test/', 'api_key' => 'NUEVA'])->assertSessionHas('success');
        $settings = EvolutionSetting::sole();
        $this->assertSame('https://evo2.test', $settings->base_url);
        $this->assertSame('NUEVA', $settings->api_key);

        $this->failStatus = 401;
        $this->put(route('personal-whatsapp.server'), ['base_url' => 'https://evo2.test'])->assertSessionHas('error');
        $this->assertStringContainsString('API key', $settings->fresh()->last_error);

        $this->post(route('personal-whatsapp.store'), ['name' => 'Otro', 'accepted_risk' => true])->assertSessionHas('error');
        $this->assertSame(0, PersonalAccount::count(), 'si Evolution falla no queda un número a medias');

        EvolutionSetting::query()->delete();
        $this->failStatus = null;
        $this->post(route('personal-whatsapp.store'), ['name' => 'Otro', 'accepted_risk' => true])->assertSessionHas('error');
    }
}
