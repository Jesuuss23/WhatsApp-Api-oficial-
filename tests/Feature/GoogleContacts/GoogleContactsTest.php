<?php

namespace Tests\Feature\GoogleContacts;

use App\Jobs\DeleteGoogleContactJob;
use App\Jobs\GoogleContactsInitialSyncJob;
use App\Jobs\PullGoogleContactsJob;
use App\Jobs\PushContactToGoogleJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\GoogleContactsSetting;
use App\Models\PersonalAccount;
use App\Models\User;
use App\Services\Google\GoogleContactsSync;
use App\Services\Google\GooglePeopleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class GoogleContactsTest extends TestCase
{
    use RefreshDatabase;

    private const PEOPLE = 'https://people.googleapis.com/v1';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.client_id' => 'client-id', 'services.google.client_secret' => 'client-secret']);
    }

    private function connect(bool $enabled = true): GoogleContactsSetting
    {
        GoogleContactsSetting::current()->forceFill([
            'is_enabled' => $enabled,
            'account_email' => 'empresa@example.com',
            'refresh_token' => 'refresh-1',
            'access_token' => 'access-1',
            'access_token_expires_at' => now()->addHour(),
            'group_resource_name' => 'contactGroups/crm',
            'connected_at' => now(),
        ])->save();

        return GoogleContactsSetting::current();
    }

    /** Cliente de la línea oficial. */
    private function apiContact(string $phone, array $attrs = []): Contact
    {
        $contact = Contact::create(array_merge(['whatsapp_id' => $phone, 'channel' => 'whatsapp', 'nombre_whatsapp' => 'Cliente '.$phone], $attrs));
        Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);

        return $contact->fresh();
    }

    private function personalAccount(): PersonalAccount
    {
        return PersonalAccount::create(['name' => 'Celular', 'user_id' => User::factory()->create()->id, 'status' => 'connected']);
    }

    private function socialUser(array $scopes, ?string $refresh = 'refresh-new', string $email = 'empresa@example.com'): SocialiteUser
    {
        return (new SocialiteUser)->setRaw(['email' => $email])->map(['id' => 'g-1', 'email' => $email])
            ->setToken('access-new')->setRefreshToken($refresh)->setExpiresIn(3600)->setApprovedScopes($scopes);
    }

    private function mockSocialite(SocialiteUser $user): void
    {
        $provider = Mockery::mock(\Laravel\Socialite\Two\GoogleProvider::class);
        $provider->shouldReceive('redirectUrl')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    public function test_only_the_super_admin_manages_the_connection(): void
    {
        $this->actingAs(User::factory()->administrator()->create())->get(route('settings.google-contacts.edit'))->assertForbidden();

        $this->apiContact('51911111111');
        $this->actingAs(User::factory()->admin()->create())->get(route('settings.google-contacts.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Settings/GoogleContacts')
                ->where('settings.connected', false)
                ->where('stats.eligible', 1)
                ->where('settings.redirect_uri', route('settings.google-contacts.callback')));
    }

    public function test_the_callback_saves_the_refresh_token_encrypted(): void
    {
        $this->mockSocialite($this->socialUser(['openid', 'email', 'https://www.googleapis.com/auth/contacts']));

        $this->actingAs(User::factory()->admin()->create())->get(route('settings.google-contacts.callback', ['code' => 'x']))
            ->assertRedirect(route('settings.google-contacts.edit'))->assertSessionHas('success');

        $s = GoogleContactsSetting::current();
        $this->assertTrue($s->isConnected());
        $this->assertSame('refresh-new', $s->refresh_token);
        $this->assertSame('empresa@example.com', $s->account_email);
        $this->assertStringNotContainsString('refresh-new', (string) \DB::table('google_contacts_settings')->value('refresh_token'));
    }

    public function test_the_callback_rejects_a_grant_without_the_contacts_permission(): void
    {
        $this->mockSocialite($this->socialUser(['openid', 'email']));

        $this->actingAs(User::factory()->admin()->create())->get(route('settings.google-contacts.callback', ['code' => 'x']))
            ->assertSessionHas('error');
        $this->assertFalse(GoogleContactsSetting::current()->isConnected());
    }

    public function test_connecting_another_google_account_forgets_the_old_links(): void
    {
        $this->connect();
        $contact = $this->apiContact('51911111111');
        $contact->forceFill(['google_resource_name' => 'people/c1', 'google_etag' => 'e1'])->saveQuietly();
        $this->mockSocialite($this->socialUser(['https://www.googleapis.com/auth/contacts'], 'refresh-new', 'otra@example.com'));

        $this->actingAs(User::factory()->admin()->create())->get(route('settings.google-contacts.callback', ['code' => 'x']));

        $this->assertNull($contact->fresh()->google_resource_name);
        $this->assertNull(GoogleContactsSetting::current()->group_resource_name);
    }

    public function test_enabling_starts_the_initial_upload(): void
    {
        Queue::fake();
        $this->connect(false);

        $this->actingAs(User::factory()->admin()->create())->put(route('settings.google-contacts.update'), ['is_enabled' => true])
            ->assertSessionHas('success');

        $this->assertTrue(GoogleContactsSetting::current()->is_enabled);
        Queue::assertPushed(GoogleContactsInitialSyncJob::class);
    }

    public function test_the_initial_upload_sends_only_official_line_contacts_with_the_crm_name(): void
    {
        $this->connect();
        GoogleContactsSetting::current()->forceFill(['group_resource_name' => null])->save();
        $official = $this->apiContact('51911111111', ['nombre_personalizado' => 'Ana Torres']);
        $both = $this->apiContact('51922222222');
        Conversation::create(['contact_id' => $both->id, 'estado' => 'humano', 'personal_account_id' => $this->personalAccount()->id]);
        // Solo escribió a un número de Evolution: es privado.
        $private = Contact::create(['whatsapp_id' => '51933333333', 'channel' => 'whatsapp']);
        Conversation::create(['contact_id' => $private->id, 'estado' => 'humano', 'personal_account_id' => $this->personalAccount()->id]);
        $messenger = Contact::create(['whatsapp_id' => 'fb:123', 'channel' => 'messenger']);
        Conversation::create(['contact_id' => $messenger->id, 'estado' => 'humano']);

        Http::fake([
            self::PEOPLE.'/contactGroups?*' => Http::response(['contactGroups' => [['resourceName' => 'contactGroups/myContacts', 'name' => 'myContacts', 'groupType' => 'SYSTEM_CONTACT_GROUP']]]),
            self::PEOPLE.'/contactGroups' => Http::response(['resourceName' => 'contactGroups/abc', 'name' => 'CRM WhatsApp']),
            self::PEOPLE.'/people:batchCreateContacts' => Http::response(['createdPeople' => [
                // Google puede responder en otro orden: se empareja por teléfono.
                ['person' => ['resourceName' => 'people/c2', 'etag' => 'e2', 'phoneNumbers' => [['value' => '+51 922 222 222']]]],
                ['person' => ['resourceName' => 'people/c1', 'etag' => 'e1', 'phoneNumbers' => [['value' => '+51911111111']]]],
            ]]),
        ]);

        (new GoogleContactsInitialSyncJob)->handle();

        $this->assertSame('people/c1', $official->fresh()->google_resource_name);
        $this->assertSame('people/c2', $both->fresh()->google_resource_name);
        $this->assertNull($private->fresh()->google_resource_name);
        $this->assertNull($messenger->fresh()->google_resource_name);
        $this->assertSame('contactGroups/abc', GoogleContactsSetting::current()->group_resource_name);
        $this->assertNotNull(GoogleContactsSetting::current()->initial_sync_finished_at);

        Http::assertSent(function (HttpRequest $r) {
            if (! str_ends_with($r->url(), ':batchCreateContacts')) {
                return false;
            }
            $people = collect($r['contacts'])->pluck('contactPerson');

            return $people->count() === 2
                && $people[0]['names'][0]['givenName'] === 'Ana Torres'
                && $people[0]['phoneNumbers'][0]['value'] === '+51911111111'
                && $people[0]['memberships'][0]['contactGroupMembership']['contactGroupResourceName'] === 'contactGroups/abc'
                && $r->header('Authorization')[0] === 'Bearer access-1';
        });
    }

    public function test_renaming_from_the_chat_panel_sends_the_new_name_to_google(): void
    {
        $this->connect();
        $contact = $this->apiContact('51911111111');
        $contact->forceFill(['google_resource_name' => 'people/c1', 'google_etag' => 'e1'])->saveQuietly();
        Queue::fake();

        $this->actingAs(User::factory()->role('Asesor')->create())
            ->putJson(route('contacts.name', $contact), ['name' => '  María Pérez '])
            ->assertOk()->assertJson(['nombre_personalizado' => 'María Pérez', 'contact_name' => 'María Pérez']);

        Queue::assertPushed(PushContactToGoogleJob::class, fn ($job) => $job->contactId === $contact->id);

        Http::fake([self::PEOPLE.'/people/c1:updateContact*' => Http::response(['resourceName' => 'people/c1', 'etag' => 'e2'])]);
        (new PushContactToGoogleJob($contact->id))->handle();

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'people/c1:updateContact')
            && $r->method() === 'PATCH' && $r['etag'] === 'e1' && $r['names'][0]['givenName'] === 'María Pérez');
        $this->assertSame('e2', $contact->fresh()->google_etag);
    }

    public function test_a_stale_etag_is_refreshed_and_retried_once(): void
    {
        $this->connect();
        $contact = $this->apiContact('51911111111');
        $contact->forceFill(['google_resource_name' => 'people/c1', 'google_etag' => 'viejo'])->saveQuietly();

        Http::fake([
            self::PEOPLE.'/people/c1:updateContact*' => Http::sequence()
                ->push(['error' => ['code' => 400, 'status' => 'FAILED_PRECONDITION', 'message' => 'etag']], 400)
                ->push(['resourceName' => 'people/c1', 'etag' => 'nuevo2']),
            self::PEOPLE.'/people/c1?*' => Http::response(['resourceName' => 'people/c1', 'etag' => 'nuevo']),
        ]);

        GoogleContactsSync::make()->push($contact);

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'updateContact') && $r['etag'] === 'nuevo');
        $this->assertSame('nuevo2', $contact->fresh()->google_etag);
    }

    public function test_the_name_of_a_private_evolution_contact_cannot_be_edited_by_others(): void
    {
        $contact = Contact::create(['whatsapp_id' => '51933333333', 'channel' => 'whatsapp']);
        Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano', 'personal_account_id' => $this->personalAccount()->id]);

        $this->actingAs(User::factory()->admin()->create())->putJson(route('contacts.name', $contact), ['name' => 'X'])->assertNotFound();
        $this->assertNull($contact->fresh()->nombre_personalizado);
    }

    public function test_pulling_brings_renamed_and_deleted_contacts_without_echoing_back(): void
    {
        $this->connect();
        $renamed = $this->apiContact('51911111111', ['nombre_personalizado' => 'Ana']);
        $renamed->forceFill(['google_resource_name' => 'people/c1', 'google_etag' => 'e1'])->saveQuietly();
        $deleted = $this->apiContact('51922222222');
        $deleted->forceFill(['google_resource_name' => 'people/c2', 'google_etag' => 'e2'])->saveQuietly();
        Queue::fake();

        Http::fake([self::PEOPLE.'/people/me/connections*' => Http::sequence()
            ->push(['connections' => [
                ['resourceName' => 'people/c1', 'etag' => 'e9', 'names' => [['displayName' => 'Ana Torres', 'givenName' => 'Ana', 'familyName' => 'Torres']]],
                ['resourceName' => 'people/otro', 'names' => [['displayName' => 'Contacto personal']]],
            ], 'nextPageToken' => 'p2'])
            ->push(['connections' => [['resourceName' => 'people/c2', 'metadata' => ['deleted' => true]]], 'nextSyncToken' => 'sync-1']),
        ]);

        (new PullGoogleContactsJob)->handle();

        $this->assertSame('Ana Torres', $renamed->fresh()->nombre_personalizado);
        $this->assertSame('e9', $renamed->fresh()->google_etag);
        $this->assertNull($deleted->fresh()->google_resource_name);
        $this->assertSame('sync-1', GoogleContactsSetting::current()->sync_token);
        Queue::assertNotPushed(PushContactToGoogleJob::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'contact.renamed_from_google']);
    }

    public function test_an_expired_sync_token_falls_back_to_a_full_listing(): void
    {
        $this->connect();
        GoogleContactsSetting::current()->forceFill(['sync_token' => 'viejo'])->save();

        Http::fake([self::PEOPLE.'/people/me/connections*' => function (HttpRequest $r) {
            return str_contains($r->url(), 'syncToken=viejo')
                ? Http::response(['error' => ['code' => 410, 'status' => 'FAILED_PRECONDITION', 'message' => 'Sync token is expired. EXPIRED_SYNC_TOKEN']], 410)
                : Http::response(['connections' => [], 'nextSyncToken' => 'nuevo']);
        }]);

        GoogleContactsSync::make()->pull();

        $this->assertSame('nuevo', GoogleContactsSetting::current()->sync_token);
    }

    public function test_an_expired_access_token_is_renewed_and_a_revoked_one_is_reported(): void
    {
        $this->connect();
        GoogleContactsSetting::current()->forceFill(['access_token_expires_at' => now()->subMinute()])->save();
        Http::fake([
            GooglePeopleClient::TOKEN_URL => Http::sequence()
                ->push(['access_token' => 'access-2', 'expires_in' => 3599])
                ->push(['error' => 'invalid_grant'], 400),
            self::PEOPLE.'/people/me/connections*' => Http::response(['connections' => [], 'nextSyncToken' => 's']),
        ]);

        GoogleContactsSync::make()->pull();

        $this->assertSame('access-2', GoogleContactsSetting::current()->access_token);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'connections') && $r->header('Authorization')[0] === 'Bearer access-2');

        GoogleContactsSetting::current()->forceFill(['access_token_expires_at' => now()->subMinute()])->save();

        (new PullGoogleContactsJob)->handle();

        $this->assertStringContainsString('Vuelve a conectar', (string) GoogleContactsSetting::current()->last_error);
    }

    public function test_a_new_official_line_conversation_queues_the_contact(): void
    {
        Queue::fake();
        $this->connect();
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'channel' => 'whatsapp']);

        Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
        Queue::assertPushed(PushContactToGoogleJob::class, 1);

        // En un número personal no.
        $other = Contact::create(['whatsapp_id' => '51922222222', 'channel' => 'whatsapp']);
        Conversation::create(['contact_id' => $other->id, 'estado' => 'humano', 'personal_account_id' => $this->personalAccount()->id]);
        Queue::assertPushed(PushContactToGoogleJob::class, 1);
    }

    public function test_nothing_is_queued_while_the_sync_is_off(): void
    {
        Queue::fake();
        $this->connect(false);
        $contact = $this->apiContact('51911111111');

        $contact->update(['nombre_personalizado' => 'Otro']);

        Queue::assertNothingPushed();
    }

    public function test_an_anonymized_contact_is_deleted_from_google(): void
    {
        $this->connect();
        $contact = $this->apiContact('51911111111');
        $contact->forceFill(['google_resource_name' => 'people/c1', 'google_etag' => 'e1'])->saveQuietly();
        Queue::fake();

        app(\App\Services\System\ContactAnonymizer::class)->anonymize($contact);

        Queue::assertPushed(DeleteGoogleContactJob::class, fn ($job) => $job->resourceName === 'people/c1');
        Queue::assertNotPushed(PushContactToGoogleJob::class);
        $this->assertNull($contact->fresh()->google_resource_name);

        Http::fake([self::PEOPLE.'/people/c1:deleteContact' => Http::response([], 200)]);
        (new DeleteGoogleContactJob('people/c1'))->handle();
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), 'people/c1:deleteContact'));
    }

    public function test_the_chat_panel_shows_the_google_status_only_when_active(): void
    {
        $contact = $this->apiContact('51911111111');
        $conversation = $contact->conversations()->first();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('chat.show', $conversation->id))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('panel.contact.google', null));

        $this->connect();
        $contact->forceFill(['google_resource_name' => 'people/c1'])->saveQuietly();
        $this->actingAs($admin)->get(route('chat.show', $conversation->id))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('panel.contact.google.synced', true));
    }
}
