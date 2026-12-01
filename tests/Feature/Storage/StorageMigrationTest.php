<?php

namespace Tests\Feature\Storage;

use App\Jobs\MigrateStorageFilesJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MediaFile;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\StorageConfig;
use App\Models\StorageMigration;
use App\Models\User;
use App\Services\Storage\LocalMediaRegistry;
use App\Services\Storage\MediaDisks;
use App\Support\MediaStore;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Almacenamiento dinámico, PR 3: al cambiar de conexión se elige entre
 * «solo nuevos» o mover los existentes en segundo plano, verificando cada
 * copia con SHA-256.
 */
class StorageMigrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('bucket-r2-uno');
        Storage::fake('bucket-r2-dos');
        $this->app->instance(MediaDisks::class, new class extends MediaDisks
        {
            protected function build(StorageConfig $config): Filesystem
            {
                return Storage::disk('bucket-'.$config->bucket);
            }
        });
        $this->admin = User::factory()->admin()->create();
        $contact = Contact::create(['whatsapp_id' => '51911111111']);
        $this->conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'abierta']);
    }

    private function connection(string $bucket): StorageConfig
    {
        return StorageConfig::create([
            'name' => $bucket, 'provider' => 'r2', 'endpoint' => 'https://abc.r2.cloudflarestorage.com', 'region' => 'auto',
            'bucket' => $bucket, 'access_key_id' => 'K', 'secret_access_key' => 'S',
        ]);
    }

    private function attach(string $path): void
    {
        $message = Message::create([
            'conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id,
            'direccion' => 'incoming', 'tipo' => 'image', 'estado' => 'delivered',
        ]);
        MessageAttachment::create(['message_id' => $message->id, 'ruta_archivo' => $path, 'mime_type' => 'image/jpeg']);
    }

    private function switchTo(?StorageConfig $config, array $choice)
    {
        $route = $config ? route('settings.storage.activate', $config) : route('settings.storage.local');

        return $this->actingAs($this->admin)->post($route, $choice);
    }

    public function test_existing_files_move_to_the_new_connection_verified_and_keeping_the_originals(): void
    {
        // Un archivo antiguo sin registro, uno registrado en el disco local y uno en otra conexión.
        Storage::disk('public')->put('chat/antigua.jpg', 'ANTIGUA');
        $this->attach('chat/antigua.jpg');
        $local = MediaStore::putContents('LOCAL', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $dos = $this->connection('r2-dos');
        StorageConfig::activate($dos);
        $remote = MediaStore::putContents('EN-DOS', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $uno = $this->connection('r2-uno');

        $this->switchTo($uno, ['mode' => 'migrate'])->assertSessionHas('success');

        $migration = StorageMigration::sole();
        $this->assertSame('completed', $migration->status);
        $this->assertSame(3, $migration->total);
        $this->assertSame(3, $migration->moved);
        $this->assertSame(0, $migration->failed);
        $this->assertSame([$uno->id], MediaFile::pluck('storage_config_id')->unique()->values()->all(), 'todos quedan en la conexión nueva');
        foreach (['chat/antigua.jpg' => 'ANTIGUA', $local => 'LOCAL', $remote => 'EN-DOS'] as $path => $contents) {
            $this->assertSame($contents, Storage::disk('bucket-r2-uno')->get($path));
            app(MediaDisks::class)->forget();
            $this->assertSame($contents, MediaStore::get($path), 'se lee desde la conexión nueva');
        }
        // Sin «borrar originales», quedan como respaldo.
        $this->assertTrue(Storage::disk('public')->exists('chat/antigua.jpg'));
        $this->assertTrue(Storage::disk('bucket-r2-dos')->exists($remote));
        $this->assertTrue($uno->fresh()->is_active);
    }

    public function test_originals_are_deleted_only_when_asked_and_after_verifying(): void
    {
        $path = MediaStore::putContents('LOCAL', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $uno = $this->connection('r2-uno');

        $this->switchTo($uno, ['mode' => 'migrate', 'delete_source' => true])->assertSessionHas('success');

        $this->assertFalse(Storage::disk('public')->exists($path));
        $this->assertSame('LOCAL', Storage::disk('bucket-r2-uno')->get($path));
        $this->assertTrue(StorageMigration::sole()->delete_source);

        // Y de vuelta al disco del servidor.
        $this->switchTo(null, ['mode' => 'migrate', 'delete_source' => true])->assertSessionHas('success');
        $this->assertSame('LOCAL', Storage::disk('public')->get($path));
        $this->assertFalse(Storage::disk('bucket-r2-uno')->exists($path));
        $this->assertNull(MediaFile::sole()->storage_config_id);
        $this->assertNull(StorageConfig::active());
    }

    public function test_a_copy_that_does_not_match_its_sha256_is_discarded_and_the_original_stays(): void
    {
        Storage::disk('public')->put('chat/dañada.jpg', 'CONTENIDO-CAMBIADO');
        MediaFile::create(['file_path' => 'chat/dañada.jpg', 'sha256_hash' => hash('sha256', 'CONTENIDO-ORIGINAL'), 'size' => 18]);
        MediaFile::create(['file_path' => 'chat/perdida.jpg', 'sha256_hash' => str_repeat('a', 64)]);
        $ok = MediaStore::putContents('BIEN', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $uno = $this->connection('r2-uno');

        $this->switchTo($uno, ['mode' => 'migrate', 'delete_source' => true]);

        $migration = StorageMigration::sole();
        $this->assertSame('completed', $migration->status);
        $this->assertSame(1, $migration->moved);
        $this->assertSame(2, $migration->failed);
        $reasons = collect($migration->errors)->pluck('reason', 'path');
        $this->assertStringContainsString('SHA-256', $reasons['chat/dañada.jpg']);
        $this->assertStringContainsString('no está', $reasons['chat/perdida.jpg']);

        $this->assertNull(MediaFile::where('file_path', 'chat/dañada.jpg')->value('storage_config_id'), 'sigue apuntando al original');
        $this->assertTrue(Storage::disk('public')->exists('chat/dañada.jpg'), 'el original no se borra');
        $this->assertFalse(Storage::disk('bucket-r2-uno')->exists('chat/dañada.jpg'), 'la copia mala se elimina');
        $this->assertSame($uno->id, MediaFile::where('file_path', $ok)->value('storage_config_id'));

        $this->actingAs($this->admin)->get(route('settings.storage.index'))->assertInertia(fn ($p) => $p
            ->where('migration.failed', 2)->where('migration.status', 'completed')->has('migration.errors', 2));
    }

    public function test_new_only_leaves_the_previous_connection_read_only(): void
    {
        $dos = $this->connection('r2-dos');
        StorageConfig::activate($dos);
        $old = MediaStore::putContents('VIEJO', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $uno = $this->connection('r2-uno');

        $this->switchTo($uno, ['mode' => 'new_only'])->assertSessionHas('success');

        $this->assertTrue($dos->fresh()->read_only);
        $this->assertSame(0, StorageMigration::count());
        $this->assertSame($dos->id, MediaFile::where('file_path', $old)->value('storage_config_id'));
        $this->assertSame('VIEJO', MediaStore::get($old));
        $new = MediaStore::putContents('NUEVO', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $this->assertTrue(Storage::disk('bucket-r2-uno')->exists($new));

        $this->switchTo($uno, [])->assertSessionHasErrors('mode');
    }

    public function test_a_migration_can_be_paused_resumed_and_cancelled(): void
    {
        Queue::fake();
        $paths = collect(range(1, 3))->map(fn ($i) => MediaStore::putContents("ARCHIVO {$i}", MediaStore::OFFICIAL, 'received/images', 'jpg'));
        $uno = $this->connection('r2-uno');

        $this->switchTo($uno, ['mode' => 'migrate']);
        Queue::assertPushed(MigrateStorageFilesJob::class);
        $migration = StorageMigration::sole();
        $this->assertSame('pending', $migration->status);

        // Cambiar otra vez mientras hay una migración abierta no se permite.
        $this->switchTo(null, ['mode' => 'new_only'])->assertSessionHas('error');
        $this->assertTrue($uno->fresh()->is_active);

        $this->actingAs($this->admin)->post(route('settings.storage.migrations.pause', $migration))->assertSessionHas('success');
        $this->assertSame('paused', $migration->fresh()->status);
        (new MigrateStorageFilesJob($migration->id))->handle(app(MediaDisks::class), app(LocalMediaRegistry::class));
        $this->assertSame(0, $migration->fresh()->moved, 'en pausa no mueve nada');
        // Un worker real suelta el bloqueo de «único» al empezar a procesar el trabajo.
        \Illuminate\Support\Facades\Cache::lock('laravel_unique_job:'.MigrateStorageFilesJob::class.':'.$migration->id)->forceRelease();

        $this->actingAs($this->admin)->post(route('settings.storage.migrations.resume', $migration))->assertSessionHas('success');
        Queue::assertPushed(MigrateStorageFilesJob::class, 2);
        (new MigrateStorageFilesJob($migration->id))->handle(app(MediaDisks::class), app(LocalMediaRegistry::class));
        $this->assertSame('completed', $migration->fresh()->status);
        $this->assertSame(3, $migration->fresh()->moved);
        $this->assertSame(3, MediaFile::where('storage_config_id', $uno->id)->count());

        // Una nueva hacia el disco local, cancelada antes de empezar.
        $this->switchTo(null, ['mode' => 'migrate']);
        $back = StorageMigration::latest('id')->first();
        $this->actingAs($this->admin)->post(route('settings.storage.migrations.cancel', $back))->assertSessionHas('success');
        (new MigrateStorageFilesJob($back->id))->handle(app(MediaDisks::class), app(LocalMediaRegistry::class));
        $this->assertSame('cancelled', $back->fresh()->status);
        $this->assertSame(3, MediaFile::where('storage_config_id', $uno->id)->count(), 'cancelada: nada se mueve');
        $this->assertSame('ARCHIVO 1', MediaStore::get($paths[0]));
    }

    public function test_a_long_migration_continues_in_another_batch(): void
    {
        Queue::fake();
        foreach (range(1, 3) as $i) {
            MediaStore::putContents("ARCHIVO {$i}", MediaStore::OFFICIAL, 'received/images', 'jpg');
        }
        $uno = $this->connection('r2-uno');
        StorageConfig::activate($uno);
        $migration = StorageMigration::create(['target_storage_config_id' => $uno->id, 'target_name' => 'r2-uno', 'status' => 'pending']);

        MigrateStorageFilesJob::$budgetSeconds = 0;
        try {
            (new MigrateStorageFilesJob($migration->id))->handle(app(MediaDisks::class), app(LocalMediaRegistry::class));
        } finally {
            MigrateStorageFilesJob::$budgetSeconds = 45;
        }

        $this->assertSame('running', $migration->fresh()->status);
        $this->assertSame(3, $migration->fresh()->total);
        Queue::assertPushed(MigrateStorageFilesJob::class, fn ($job) => $job->migrationId === $migration->id);
    }
}
