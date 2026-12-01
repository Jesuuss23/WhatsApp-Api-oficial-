<?php

namespace Tests\Feature\System;

use App\Jobs\HeartbeatJob;
use App\Jobs\RunBackupJob;
use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\Conversation;
use App\Models\ErrorReport;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\Order;
use App\Models\SystemBackup;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WhatsAppWebhookEvent;
use App\Notifications\SystemAlert;
use App\Services\System\BackupService;
use App\Services\System\DatabaseDumper;
use App\Services\System\DataRetention;
use App\Services\System\ErrorReporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

class ProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    // --- Copias de seguridad ----------------------------------------------

    private function fakeDumper(bool $fail = false): void
    {
        $this->mock(DatabaseDumper::class, function ($mock) use ($fail) {
            $mock->shouldReceive('driver')->andReturn('mysql');
            $dump = $mock->shouldReceive('dump');
            $fail
                ? $dump->andThrow(new RuntimeException('mysqldump falló: acceso denegado'))
                : $dump->andReturnUsing(function (string $dir) {
                    file_put_contents("{$dir}/database.sql", "-- volcado de prueba\nCREATE TABLE x (id int);\n");

                    return 'database.sql';
                });
        });
    }

    public function test_backup_packs_uploads_and_verifies(): void
    {
        Storage::fake('backups');
        $this->fakeDumper();

        $backup = app(BackupService::class)->run('manual');

        $this->assertSame('ok', $backup->status, (string) $backup->error);
        Storage::disk('backups')->assertExists($backup->path);
        $this->assertSame(64, strlen($backup->checksum));
        $this->assertGreaterThan(0, $backup->size);

        $verified = app(BackupService::class)->verify($backup);
        $this->assertSame('ok', $verified->verify_result, (string) $verified->verify_message);
    }

    public function test_tampered_backup_fails_verification_and_alerts(): void
    {
        Storage::fake('backups');
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $this->fakeDumper();
        $backup = app(BackupService::class)->run();

        Storage::disk('backups')->put($backup->path, 'archivo dañado');
        $verified = app(BackupService::class)->verify($backup);

        $this->assertSame('failed', $verified->verify_result);
        $this->assertStringContainsString('huella', $verified->verify_message);
        Notification::assertSentTo($admin, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'backup_failed');
    }

    public function test_failed_backup_is_recorded_and_alerts(): void
    {
        Storage::fake('backups');
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $this->fakeDumper(fail: true);

        $backup = app(BackupService::class)->run();

        $this->assertSame('failed', $backup->status);
        $this->assertStringContainsString('acceso denegado', $backup->error);
        Notification::assertSentTo($admin, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'backup_failed');
    }

    public function test_prune_removes_old_copies_but_never_the_last_good_one(): void
    {
        Storage::fake('backups');
        config(['backup.keep_days' => 14]);
        Storage::disk('backups')->put('a.tar.gz', 'x');
        Storage::disk('backups')->put('b.tar.gz', 'x');
        $old = SystemBackup::create(['status' => 'ok', 'disk' => 'backups', 'path' => 'a.tar.gz']);
        $old->forceFill(['created_at' => now()->subDays(30)])->save();
        $lastGood = SystemBackup::create(['status' => 'ok', 'disk' => 'backups', 'path' => 'b.tar.gz']);
        $lastGood->forceFill(['created_at' => now()->subDays(20)])->save();

        $this->assertSame(1, app(BackupService::class)->prune());

        Storage::disk('backups')->assertMissing('a.tar.gz');
        Storage::disk('backups')->assertExists('b.tar.gz');
    }

    public function test_panel_queues_backup_on_the_long_queue(): void
    {
        Bus::fake();
        $this->actingAs(User::factory()->admin()->create())->post(route('system.backups.run'))->assertRedirect();

        Bus::assertDispatched(RunBackupJob::class, fn ($job) => $job->connection === 'long' && $job->action === 'backup');
    }

    // --- Errores ------------------------------------------------------------

    public function test_errors_are_grouped_and_alert_once_per_hour(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $reporter = app(ErrorReporter::class);

        // Mismo lugar del código, distinto número: es el mismo error.
        $fail = fn (int $id) => new RuntimeException("Pedido {$id} sin cliente");
        $reporter->capture($fail(15));
        $reporter->capture($fail(16));

        $this->assertSame(1, ErrorReport::count());
        $this->assertSame(2, ErrorReport::first()->count);
        Notification::assertSentToTimes($admin, SystemAlert::class, 1);
    }

    // --- Segundo factor -------------------------------------------------------

    private function otp(string $secret = self::SECRET): string
    {
        return app(Google2FA::class)->getCurrentOtp($secret);
    }

    public function test_admin_without_two_factor_must_set_it_up(): void
    {
        $admin = User::factory()->admin()->withoutTwoFactor()->create();

        $this->actingAs($admin)->get('/dashboard')->assertRedirect(route('two-factor.setup'));
        $this->actingAs($admin)->get(route('two-factor.setup'))->assertOk();

        $secret = session('2fa.setup.secret');
        $this->actingAs($admin)->post(route('two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->actingAs($admin)->post(route('two-factor.confirm'), ['code' => $this->otp($secret)])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('recoveryCodes');

        $admin->refresh();
        $this->assertTrue($admin->hasTwoFactor());
        $this->assertCount(8, $admin->two_factor_recovery_codes);
        $this->actingAs($admin)->get('/dashboard')->assertOk();
    }

    public function test_asesor_is_not_forced_to_use_two_factor(): void
    {
        $this->actingAs(User::factory()->role('Asesor')->create())->get('/dashboard')->assertOk();
    }

    public function test_login_with_two_factor_needs_the_code(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'secreto-largo-1']);

        $this->post('/login', ['email' => $admin->email, 'password' => 'secreto-largo-1'])->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        $this->post(route('two-factor.challenge'), ['code' => '123456'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $code = $this->otp();
        $this->post(route('two-factor.challenge'), ['code' => $code])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin);

        // El mismo código no sirve dos veces.
        auth()->logout();
        $this->post('/login', ['email' => $admin->email, 'password' => 'secreto-largo-1']);
        $this->post(route('two-factor.challenge'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_recovery_code_works_only_once(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'secreto-largo-1']);

        $this->post('/login', ['email' => $admin->email, 'password' => 'secreto-largo-1']);
        $this->post(route('two-factor.challenge'), ['recovery_code' => 'aaaaa-bbbbb'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin);
        $this->assertSame(['CCCCC-DDDDD'], $admin->fresh()->two_factor_recovery_codes);

        auth()->logout();
        $this->post('/login', ['email' => $admin->email, 'password' => 'secreto-largo-1']);
        $this->post(route('two-factor.challenge'), ['recovery_code' => 'AAAAA-BBBBB'])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    public function test_required_roles_cannot_disable_and_admin_can_reset(): void
    {
        $supervisor = User::factory()->role('Supervisor')->create(['password' => 'secreto-largo-1']);
        $this->actingAs($supervisor)->delete(route('two-factor.disable'), ['password' => 'secreto-largo-1'])->assertSessionHas('error');
        $this->assertTrue($supervisor->fresh()->hasTwoFactor());

        $this->actingAs(User::factory()->admin()->create())->delete(route('admin.users.two-factor.reset', $supervisor))->assertRedirect();
        $this->assertFalse($supervisor->fresh()->hasTwoFactor());
        $this->assertDatabaseHas('audit_logs', ['action' => 'two_factor.reset']);
    }

    // --- Conservación y anonimización ---------------------------------------

    private function customer(): array
    {
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa Pérez']);
        $conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
        $order = Order::create([
            'conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'seller_type' => 'ia',
            'client_name' => 'Rosa Pérez', 'phone' => '51911111111', 'address' => 'Av. Los Olivos 123', 'district' => 'SJL',
            'order_details' => '2 x Cuy', 'subtotal' => 90, 'delivery_cost' => 0, 'total' => 90, 'status' => 'entregado',
            'payment_proof_photo' => 'payment_proofs/rosa.jpg',
        ]);

        return [$contact, $conversation, $order];
    }

    public function test_admin_anonymizes_a_contact_keeping_the_sale(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('payment_proofs/rosa.jpg', 'img');
        Storage::disk('public')->put('chat/audio.ogg', 'ogg');
        [$contact, $conversation, $order] = $this->customer();
        $message = Message::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'direccion' => 'incoming', 'tipo' => 'audio', 'texto_cuerpo' => 'Vivo en Av. Los Olivos']);
        MessageAttachment::create(['message_id' => $message->id, 'ruta_archivo' => '/storage/chat/audio.ogg']);
        ContactNote::create(['contact_id' => $contact->id, 'body' => 'Cliente frecuente']);

        $this->actingAs(User::factory()->role('Supervisor')->create())
            ->postJson(route('contacts.anonymize', $contact), ['confirm' => 'ANONIMIZAR'])->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())
            ->postJson(route('contacts.anonymize', $contact), ['confirm' => 'anonimizar'])->assertStatus(422);
        $this->actingAs(User::factory()->admin()->create())
            ->postJson(route('contacts.anonymize', $contact), ['confirm' => 'ANONIMIZAR'])->assertOk()->assertJson(['messages' => 1, 'orders' => 1]);

        $contact->refresh();
        $order->refresh();
        $this->assertSame('anon-'.$contact->id, $contact->whatsapp_id);
        $this->assertSame(0, Message::count());
        $this->assertSame(0, ContactNote::count());
        $this->assertSame('Cliente anonimizado', $order->client_name);
        $this->assertSame('', $order->address);
        $this->assertNull($order->payment_proof_photo);
        $this->assertSame(90.0, (float) $order->total);
        Storage::disk('public')->assertMissing('payment_proofs/rosa.jpg');
        Storage::disk('public')->assertMissing('chat/audio.ogg');
        $this->assertDatabaseHas('audit_logs', ['action' => 'contact.anonymized']);
    }

    public function test_retention_deletes_only_what_is_past_the_limit(): void
    {
        Storage::fake('public');
        [$contact, $conversation] = $this->customer();
        $old = Message::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'direccion' => 'incoming', 'tipo' => 'text', 'texto_cuerpo' => 'viejo']);
        $old->forceFill(['created_at' => now()->subDays(400)])->save();
        $recent = Message::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'direccion' => 'incoming', 'tipo' => 'text', 'texto_cuerpo' => 'nuevo']);
        $event = WhatsAppWebhookEvent::create(['payload' => ['x' => 1], 'status' => 'processed']);
        $event->forceFill(['created_at' => now()->subDays(40)])->save();
        WhatsAppWebhookEvent::create(['payload' => ['x' => 2], 'status' => 'processed']);

        // En 0 no se borra ningún mensaje; los eventos crudos sí (30 días).
        $stats = app(DataRetention::class)->run();
        $this->assertSame(0, $stats['messages']);
        $this->assertSame(1, $stats['webhook_events']);

        SystemSetting::current()->update(['retention_messages_days' => 365]);
        $stats = app(DataRetention::class)->run();

        $this->assertSame(1, $stats['messages']);
        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertSame(1, WhatsAppWebhookEvent::count());
    }

    // --- Estado del sistema -------------------------------------------------

    public function test_heartbeat_marks_scheduler_and_queue(): void
    {
        $this->artisan('system:heartbeat')->assertSuccessful();

        $this->assertNotNull(Cache::get('heartbeat:scheduler'));
        $this->assertNotNull(Cache::get('heartbeat:queue'), 'con la cola sync el trabajo se procesa al instante');
        $this->assertSame('ok', app(\App\Services\Alerts\HealthMonitor::class)->checkQueue()['status']);
    }

    public function test_heartbeat_waits_for_the_previous_probe(): void
    {
        Bus::fake([HeartbeatJob::class]);
        $this->artisan('system:heartbeat');
        $this->artisan('system:heartbeat');

        Bus::assertDispatchedTimes(HeartbeatJob::class, 1);
    }

    public function test_system_page_is_admin_only_and_check_command_runs(): void
    {
        $this->actingAs(User::factory()->role('Supervisor')->create())->get(route('system.index'))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get(route('system.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('System/Index')->has('checks.backups')->has('checks.queue'));

        $this->artisan('system:check')->expectsOutputToContain('Copias de seguridad');
    }

    public function test_retention_settings_are_validated(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->put(route('system.retention.update'), ['retention_messages_days' => 7, 'retention_media_days' => 0, 'retention_closed_contacts_days' => 0])
            ->assertSessionHasErrors('retention_messages_days');

        $this->actingAs($admin)->put(route('system.retention.update'), ['retention_messages_days' => 90, 'retention_media_days' => 365, 'retention_closed_contacts_days' => 0])
            ->assertSessionHasNoErrors();
        $this->assertSame(90, SystemSetting::current()->retention_media_days, 'los archivos no duran más que sus mensajes');
    }
}
