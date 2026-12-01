<?php

namespace Tests\Feature\Security;

use App\Models\SystemSetting;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\BackupResetPassword;
use App\Notifications\EmergencyAccessUsed;
use App\Notifications\NewDeviceSignIn;
use App\Notifications\VerifyBackupEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Tests\TestCase;
use Webauthn\AuthenticatorData;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Seguridad, PR 3: llaves de acceso, entrar con Google (solo usuarios que
 * existen), correo de respaldo y acceso de emergencia desde el servidor.
 */
class PasswordlessAndRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Clave-Segura-2026!';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    // ----- Llaves de acceso ------------------------------------------------

    /** Credencial con forma válida (criptográficamente vacía): la verificación real se simula. */
    private function assertion(): array
    {
        $rawId = random_bytes(16);
        $clientData = json_encode(['type' => 'webauthn.get', 'challenge' => Base64UrlSafe::encodeUnpadded(random_bytes(32)), 'origin' => 'http://localhost']);
        $authData = hash('sha256', 'localhost', true).chr(AuthenticatorData::FLAG_UP).pack('N', 0);

        return [
            'id' => Base64UrlSafe::encodeUnpadded($rawId), 'type' => 'public-key', 'rawId' => Base64UrlSafe::encodeUnpadded($rawId),
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
                'signature' => Base64UrlSafe::encodeUnpadded(random_bytes(64)),
            ],
        ];
    }

    private function passkeyLogin(User $user)
    {
        $passkey = $user->passkeys()->create(['name' => 'Laptop', 'credential_id' => 'cred-'.$user->id, 'credential' => []]);
        $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->andReturn($passkey);
        $options = PublicKeyCredentialRequestOptions::create(challenge: random_bytes(32), rpId: 'localhost');

        return $this->withSession(['passkey.verification_options' => WebAuthn::toJson($options)])
            ->postJson('/passkeys/login', ['credential' => $this->assertion()]);
    }

    public function test_a_passkey_signs_in_without_the_phone_code_and_registers_the_device(): void
    {
        $super = User::factory()->admin()->create();

        $this->getJson('/passkeys/login/options')->assertOk()->assertJsonStructure(['options' => ['challenge']]);
        $this->passkeyLogin($super)->assertOk()->assertJson(['redirect' => url('/dashboard')]);

        $this->assertAuthenticatedAs($super);
        $this->assertSame($super->id, TrustedDevice::sole()->user_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.passkey_login']);
        $this->get('/dashboard')->assertOk();
    }

    public function test_a_passkey_does_not_skip_the_network_rule_or_a_disabled_user(): void
    {
        $super = User::factory()->admin()->create();
        SystemSetting::current()->update(['superadmin_allowed_ips' => ['10.8.0.0/24']]);
        $this->passkeyLogin($super)->assertUnprocessable()->assertJsonValidationErrors('credential');
        $this->assertGuest();

        $off = User::factory()->role('Asesor')->create(['activo' => false]);
        $this->passkeyLogin($off)->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_adding_a_passkey_needs_the_password_and_deleting_one_too(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class); // varios pasos seguidos del mismo usuario
        $user = User::factory()->role('Asesor')->create(['password' => self::PASSWORD]);

        $this->actingAs($user)->getJson(route('passkey.registration-options'))->assertStatus(423);
        $this->actingAs($user)->postJson(route('profile.passkeys.confirm-password'), ['password' => 'mala'])->assertJsonValidationErrors('password');
        $this->actingAs($user)->postJson(route('profile.passkeys.confirm-password'), ['password' => self::PASSWORD])->assertNoContent();
        $this->actingAs($user)->getJson(route('passkey.registration-options'))->assertOk()->assertJsonStructure(['options' => ['challenge', 'user']]);

        $passkey = $user->passkeys()->create(['name' => 'Celular', 'credential_id' => 'c1', 'credential' => []]);
        $other = User::factory()->role('Asesor')->create()->passkeys()->create(['name' => 'Ajena', 'credential_id' => 'c2', 'credential' => []]);
        $this->actingAs($user)->get(route('profile.edit'))->assertInertia(fn ($p) => $p->where('passkeys.0.name', 'Celular'));

        $this->actingAs($user)->delete(route('profile.passkeys.destroy', $other), ['password' => self::PASSWORD])->assertNotFound();
        $this->actingAs($user)->delete(route('profile.passkeys.destroy', $passkey), ['password' => 'mala'])->assertSessionHasErrors('password');
        $this->actingAs($user)->delete(route('profile.passkeys.destroy', $passkey), ['password' => self::PASSWORD])->assertSessionHas('success');
        $this->assertModelMissing($passkey);
    }

    // ----- Google ------------------------------------------------------------

    private ?GoogleUser $googleUser = null;

    private function google(string $email, string $id = 'g-1', bool $verified = true): void
    {
        config(['services.google.client_id' => 'cliente', 'services.google.client_secret' => 'secreto']);
        if (! $this->googleUser) {
            Socialite::shouldReceive('driver->user')->andReturnUsing(fn () => $this->googleUser);
        }
        $this->googleUser = (new GoogleUser)->setRaw(['email_verified' => $verified])->map(['id' => $id, 'email' => $email, 'name' => 'X']);
    }

    public function test_google_signs_in_only_existing_users_and_still_asks_for_the_code(): void
    {
        $asesor = User::factory()->role('Asesor')->create(['email' => 'rosa@tienda.pe']);
        $super = User::factory()->admin()->create(['email' => 'jefe@tienda.pe']);

        $this->get(route('login'))->assertInertia(fn ($p) => $p->where('googleEnabled', false));
        $this->get(route('google.redirect'))->assertNotFound();

        $this->google('nadie@gmail.com');
        $this->get(route('google.callback'))->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(0, User::where('email', 'nadie@gmail.com')->count(), 'nadie se registra con Google');

        $this->get(route('google.callback'))->assertRedirect(route('login'));
        $this->google('ROSA@tienda.pe', 'g-rosa');
        $this->get(route('google.callback'))->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($asesor);
        $this->assertSame('g-rosa', $asesor->fresh()->google_id);

        auth()->logout();
        $this->google('jefe@tienda.pe', 'g-jefe');
        $this->get(route('google.callback'))->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
    }

    public function test_google_rejects_unverified_emails_and_a_different_linked_account(): void
    {
        User::factory()->role('Asesor')->create(['email' => 'rosa@tienda.pe', 'google_id' => 'g-original']);

        $this->google('rosa@tienda.pe', 'g-original', verified: false);
        $this->get(route('google.callback'))->assertSessionHasErrors(['email' => 'Tu cuenta de Google no tiene el correo verificado.']);

        $this->google('rosa@tienda.pe', 'g-otra');
        $this->get(route('google.callback'))->assertSessionHasErrors(['email' => 'Esta cuenta de Google no es la que está vinculada a tu usuario.']);
        $this->assertGuest();
    }

    // ----- Correo de respaldo ----------------------------------------------

    public function test_the_backup_email_is_confirmed_and_then_used_for_recovery_and_alerts(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class); // varios pasos seguidos del mismo usuario
        $user = User::factory()->role('Asesor')->create(['email' => 'rosa@tienda.pe', 'password' => self::PASSWORD]);

        $this->actingAs($user)->put(route('profile.backup-email'), ['backup_email' => 'rosa@tienda.pe', 'password' => self::PASSWORD])->assertSessionHasErrors('backup_email');
        $this->actingAs($user)->put(route('profile.backup-email'), ['backup_email' => 'Rosa.Personal@gmail.com', 'password' => self::PASSWORD])->assertSessionHas('success');
        $this->assertSame('rosa.personal@gmail.com', $user->fresh()->backup_email);
        $this->assertNull($user->fresh()->verifiedBackupEmail());

        // Sin confirmar no sirve para recuperar.
        auth()->logout();
        $this->post(route('password.email'), ['email' => 'rosa.personal@gmail.com'])->assertSessionHasErrors('email');

        $link = null;
        Notification::assertSentOnDemand(VerifyBackupEmail::class, function ($n, $channels, $notifiable) use (&$link) {
            $link = $n->url();

            return $notifiable->routes['mail'] === 'rosa.personal@gmail.com';
        });
        $this->get($link.'0')->assertForbidden(); // firma alterada
        $this->get($link)->assertRedirect(route('login'));
        $this->assertSame('rosa.personal@gmail.com', $user->fresh()->verifiedBackupEmail());

        $this->post(route('password.email'), ['email' => 'rosa.personal@gmail.com'])->assertSessionHas('status');
        Notification::assertSentOnDemand(BackupResetPassword::class, fn ($n, $c, AnonymousNotifiable $to) => $to->routes['mail'] === 'rosa.personal@gmail.com'
            && str_contains($n->toMail($to)->actionUrl, urlencode('rosa@tienda.pe')));

        // Los avisos de seguridad llegan a los dos correos.
        $user->trustedDevices()->create(['token_hash' => hash('sha256', 'x'), 'name' => 'Primero']);
        $this->post('/login', ['email' => 'rosa@tienda.pe', 'password' => self::PASSWORD])->assertRedirect('/dashboard');
        $device = TrustedDevice::latest('id')->first();
        $this->assertSame(['rosa@tienda.pe', 'rosa.personal@gmail.com'], $user->fresh()->routeNotificationForMail(new NewDeviceSignIn($device)));
        $this->assertSame('rosa@tienda.pe', $user->fresh()->routeNotificationForMail());

        // Cambiar el correo de respaldo pide confirmarlo otra vez y el enlace viejo deja de servir.
        $this->actingAs($user->fresh())->put(route('profile.backup-email'), ['backup_email' => 'otro@gmail.com', 'password' => self::PASSWORD]);
        $this->assertNull($user->fresh()->verifiedBackupEmail());
        $this->get($link)->assertForbidden();
    }

    // ----- Emergencia --------------------------------------------------------

    public function test_the_emergency_link_is_single_use_and_skips_code_and_network(): void
    {
        $super = User::factory()->admin()->create(['email' => 'jefe@tienda.pe']);
        User::factory()->administrator()->create(['email' => 'admin@tienda.pe']);
        SystemSetting::current()->update(['superadmin_allowed_ips' => ['10.8.0.0/24']]);

        $this->artisan('security:emergency-access', ['email' => 'admin@tienda.pe'])->assertFailed();
        $this->artisan('security:emergency-access', ['email' => 'jefe@tienda.pe'])->expectsOutputToContain('/emergency/')->assertSuccessful();
        $url = app(\App\Services\Auth\EmergencyAccess::class)->issue($super);

        $this->get($url)->assertRedirect(route('profile.edit'));
        $this->assertAuthenticatedAs($super);
        $this->get(route('profile.edit'))->assertOk(); // la red no lo bloquea en esta sesión
        $this->assertDatabaseHas('audit_logs', ['action' => 'security.emergency_used']);
        Notification::assertSentTo($super, EmergencyAccessUsed::class);

        auth()->logout();
        $this->flushSession();
        $this->get($url)->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->get(route('emergency.access', 'inventado'))->assertSessionHasErrors('email');
    }
}
