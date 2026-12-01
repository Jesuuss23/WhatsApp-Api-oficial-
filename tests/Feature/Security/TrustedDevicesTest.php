<?php

namespace Tests\Feature\Security;

use App\Models\SystemSetting;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\NewDeviceSignIn;
use App\Services\Auth\Devices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Seguridad, PR 2: dispositivos de confianza (no vuelven a pedir el código),
 * aviso por correo al entrar desde uno nuevo, «Mis dispositivos» y las redes
 * desde las que puede entrar el Superadministrador.
 */
class TrustedDevicesTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private const PASSWORD = 'Clave-Segura-2026!';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function otp(): string
    {
        return app(Google2FA::class)->getCurrentOtp(self::SECRET);
    }

    /** Entra con contraseña (y código si lo pide); devuelve el valor de la cookie del dispositivo. */
    private function signIn(User $user, ?string $deviceCookie = null, bool $trust = false): array
    {
        $name = app(Devices::class)->cookieName($user);
        $client = $deviceCookie ? $this->withCookie($name, $deviceCookie) : $this;
        $login = $client->post('/login', ['email' => $user->email, 'password' => self::PASSWORD]);
        $askedCode = $login->isRedirect(route('two-factor.challenge'));
        $last = $login;
        if ($askedCode) {
            \Illuminate\Support\Facades\Cache::flush(); // el mismo código no sirve dos veces
            $last = $client->post(route('two-factor.challenge'), ['code' => $this->otp(), 'trust_device' => $trust]);
        }
        $last->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $cookie = $last->getCookie($name)?->getValue() ?? $deviceCookie;
        auth()->logout();
        $this->flushSession();
        $this->defaultCookies = []; // el siguiente intento es otro navegador salvo que se pase la cookie

        return [$askedCode, $cookie];
    }

    public function test_a_trusted_device_skips_the_code_and_a_new_one_asks_for_it_and_sends_an_email(): void
    {
        $admin = User::factory()->admin()->create(['password' => self::PASSWORD]);

        [$asked, $cookie] = $this->signIn($admin, trust: true);
        $this->assertTrue($asked);
        $device = TrustedDevice::sole();
        $this->assertTrue($device->isTrusted());
        $this->assertSame(30, (int) round(now()->diffInDays($device->trusted_until)));
        Notification::assertNothingSent(); // el primero no tiene con qué compararse

        // Mismo navegador: entra sin código.
        [$asked] = $this->signIn($admin, $cookie);
        $this->assertFalse($asked);
        $this->assertSame(1, TrustedDevice::count());

        // Otro navegador: pide el código y avisa por correo.
        [$asked] = $this->signIn($admin);
        $this->assertTrue($asked);
        $this->assertSame(2, TrustedDevice::count());
        Notification::assertSentTo($admin, NewDeviceSignIn::class, fn ($n) => str_contains($n->toMail($admin)->subject, 'Nuevo inicio de sesión'));
    }

    public function test_without_ticking_trust_the_device_is_remembered_but_still_asks_for_the_code(): void
    {
        $admin = User::factory()->admin()->create(['password' => self::PASSWORD]);

        [, $cookie] = $this->signIn($admin);
        [$asked] = $this->signIn($admin, $cookie);

        $this->assertTrue($asked);
        $this->assertSame(1, TrustedDevice::count(), 'se reconoce el mismo dispositivo');
        $this->assertFalse(TrustedDevice::sole()->isTrusted());
    }

    public function test_trust_expires_and_can_be_disabled(): void
    {
        $admin = User::factory()->admin()->create(['password' => self::PASSWORD]);
        [, $cookie] = $this->signIn($admin, trust: true);

        $this->travel(31)->days();
        [$asked] = $this->signIn($admin, $cookie);
        $this->assertTrue($asked, 'venció la confianza');

        config(['security.trusted_device_days' => 0]);
        [, $cookie] = $this->signIn($admin, $cookie, trust: true);
        $this->assertFalse(TrustedDevice::sole()->isTrusted());
    }

    public function test_revoking_a_device_signs_it_out_even_with_remember_me(): void
    {
        $user = User::factory()->role('Asesor')->create();
        $this->actingAs($user)->get('/dashboard')->assertOk();
        $mine = TrustedDevice::sole();
        $other = $user->trustedDevices()->create(['token_hash' => hash('sha256', 'otro'), 'name' => 'Chrome en Android']);

        $this->actingAs($user)->get(route('profile.edit'))->assertInertia(fn ($p) => $p
            ->has('devices', 2)->where('devices', fn ($d) => collect($d)->firstWhere('id', $mine->id)['current'] === true));

        // La sesión del otro dispositivo se cierra en su siguiente visita…
        $this->actingAs($user)->delete(route('profile.devices.destroy', $other))->assertSessionHas('success');
        $this->assertModelMissing($other);
        $this->actingAs($user)->withSession(['device_id' => $other->id, 'device_user_id' => $user->id])
            ->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();

        // …y si vuelve con «recordarme», su cookie ya no vale.
        $this->flushSession();
        $this->actingAs($user)->withCookie(app(Devices::class)->cookieName($user), 'otro')
            ->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_close_all_other_devices_and_the_current_one(): void
    {
        $user = User::factory()->role('Asesor')->create();
        $stranger = User::factory()->role('Asesor')->create();
        $this->actingAs($user)->get('/dashboard');
        $user->trustedDevices()->create(['token_hash' => hash('sha256', 'a'), 'name' => 'A']);
        $user->trustedDevices()->create(['token_hash' => hash('sha256', 'b'), 'name' => 'B']);
        $foreign = $stranger->trustedDevices()->create(['token_hash' => hash('sha256', 'c'), 'name' => 'C']);

        $this->actingAs($user)->delete(route('profile.devices.destroy', $foreign))->assertNotFound();
        $this->actingAs($user)->delete(route('profile.devices.destroy-others'))->assertSessionHas('success', fn ($m) => str_contains($m, '2 dispositivo'));
        $this->assertSame(1, $user->trustedDevices()->count());

        $this->actingAs($user)->delete(route('profile.devices.destroy', $user->trustedDevices()->sole()))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertModelExists($foreign);
    }

    public function test_resetting_the_second_factor_removes_trust(): void
    {
        $admin = User::factory()->administrator()->create(['password' => self::PASSWORD]);
        $super = User::factory()->admin()->create();
        [, $cookie] = $this->signIn($admin, trust: true);
        $device = TrustedDevice::sole();

        $this->actingAs($admin)->withSession(['device_id' => $device->id, 'device_user_id' => $admin->id])
            ->delete(route('profile.devices.untrust', $device))->assertSessionHas('success');
        $this->assertFalse($device->fresh()->isTrusted());

        $device->update(['trusted_until' => now()->addDays(10)]);
        $this->actingAs($super)->delete(route('admin.users.two-factor.reset', $admin))->assertSessionHas('success');
        $this->assertFalse($device->fresh()->isTrusted());
    }

    public function test_the_superadmin_only_enters_from_the_allowed_networks(): void
    {
        $super = User::factory()->admin()->create(['password' => self::PASSWORD]);
        $admin = User::factory()->administrator()->create();
        SystemSetting::current()->update(['superadmin_allowed_ips' => ['10.8.0.0/24']]);

        $this->post('/login', ['email' => $super->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['action' => 'security.ip_blocked']);

        $this->actingAs($super)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->actingAs($admin)->get('/dashboard')->assertOk(); // la regla es solo para el Superadministrador
        auth()->logout();
        $this->flushSession();

        $this->withServerVariables(['REMOTE_ADDR' => '10.8.0.7'])
            ->post('/login', ['email' => $super->email, 'password' => self::PASSWORD])->assertRedirect(route('two-factor.challenge'));
    }

    public function test_the_superadmin_edits_the_list_without_locking_themselves_out(): void
    {
        $super = User::factory()->admin()->create(['password' => self::PASSWORD]);
        $admin = User::factory()->administrator()->create(['password' => self::PASSWORD]);
        $save = fn (User $u, string $ips) => $this->actingAs($u)->put(route('profile.allowed-ips'), ['ips' => $ips, 'password' => self::PASSWORD]);

        $save($admin, '127.0.0.1')->assertForbidden();
        $save($super, 'oficina')->assertSessionHasErrors('ips');
        $save($super, '10.8.0.0/33')->assertSessionHasErrors('ips');
        $save($super, '10.8.0.0/24')->assertSessionHasErrors(['ips' => 'Tu IP actual (127.0.0.1) no está en la lista: te quedarías fuera. Agrégala primero.']);
        $this->actingAs($super)->put(route('profile.allowed-ips'), ['ips' => '127.0.0.1', 'password' => 'mala'])->assertSessionHasErrors('password');

        $save($super, "10.8.0.0/24\n127.0.0.1, 2001:db8::/32")->assertSessionHas('success');
        $this->assertSame(['10.8.0.0/24', '127.0.0.1', '2001:db8::/32'], SystemSetting::current()->superadmin_allowed_ips);
        $this->actingAs($super)->get(route('profile.edit'))->assertInertia(fn ($p) => $p
            ->where('allowedIps.current', '127.0.0.1')->has('allowedIps.list', 3));
        $this->actingAs($admin)->get(route('profile.edit'))->assertInertia(fn ($p) => $p->where('allowedIps', null));

        // Plan de rescate desde el servidor.
        $this->artisan('security:superadmin-ips', ['--add' => ['190.1.2.3']])->expectsOutputToContain('190.1.2.3')->assertSuccessful();
        $this->artisan('security:superadmin-ips', ['--add' => ['nada']])->assertFailed();
        $this->artisan('security:superadmin-ips', ['--clear' => true])->expectsOutputToContain('cualquier red')->assertSuccessful();
        $this->assertNull(SystemSetting::current()->fresh()->superadmin_allowed_ips);
    }

    public function test_devices_get_a_readable_name(): void
    {
        $this->assertSame('Chrome en Windows', Devices::describe('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'));
        $this->assertSame('Safari en iPhone', Devices::describe('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Edge en Windows', Devices::describe('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 Edg/131.0'));
        $this->assertSame('Navegador', Devices::describe(null));
    }
}
