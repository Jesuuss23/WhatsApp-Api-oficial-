<?php

namespace Tests\Feature\Storage;

use App\Models\MediaFile;
use App\Models\StorageConfig;
use App\Models\User;
use App\Services\Storage\MediaDisks;
use App\Support\MediaStore;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Almacenamiento dinámico, PR 1: conexiones S3 / R2 desde el panel, disco
 * resuelto por la conexión de cada archivo y registro central con sha256.
 */
class StorageConfigTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('bucket-crm-archivos');
        Storage::fake('bucket-otro');
        $this->admin = User::factory()->admin()->create();
        // Sin red: cada conexión usa un disco falso propio; el bucket «roto» falla como un S3 con llaves malas.
        $this->app->instance(MediaDisks::class, new class extends MediaDisks
        {
            protected function build(StorageConfig $config): Filesystem
            {
                if ($config->bucket === 'roto') {
                    throw new RuntimeException('Error executing "PutObject": 403 Forbidden InvalidAccessKeyId');
                }

                return Storage::disk('bucket-'.$config->bucket);
            }
        });
    }

    private function r2(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'R2 producción', 'provider' => 'r2', 'endpoint' => 'https://abc123.r2.cloudflarestorage.com/',
            'bucket' => 'crm-archivos', 'access_key_id' => 'AKIA-R2-1234', 'secret_access_key' => 'SECRETO', 'use_path_style' => false,
        ];
    }

    public function test_admin_adds_an_r2_connection_with_encrypted_keys_and_a_real_check(): void
    {
        $this->actingAs($this->admin)->post(route('settings.storage.store'), $this->r2())
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'archivo de prueba'));

        $config = StorageConfig::sole();
        $this->assertSame('https://abc123.r2.cloudflarestorage.com', $config->endpoint);
        $this->assertSame('auto', $config->region);
        $this->assertSame('AKIA-R2-1234', $config->access_key_id);
        $this->assertFalse($config->is_active, 'agregar no la activa');
        $this->assertNotNull($config->last_checked_at);
        $raw = \DB::table('storage_configs')->value('secret_access_key');
        $this->assertStringNotContainsString('SECRETO', $raw, 'la llave queda cifrada');
        $this->assertSame([], Storage::disk('bucket-crm-archivos')->allFiles(), 'el archivo de prueba se borra');

        // Editar sin llaves conserva las anteriores.
        $this->actingAs($this->admin)->put(route('settings.storage.update', $config), $this->r2(['name' => 'R2', 'access_key_id' => '', 'secret_access_key' => '']))
            ->assertSessionHas('success');
        $this->assertSame('SECRETO', $config->fresh()->secret_access_key);

        $this->actingAs($this->admin)->get(route('settings.storage.index'))->assertInertia(fn ($p) => $p->component('Settings/Storage')
            ->where('configs.0.name', 'R2')->where('configs.0.access_key_masked', '••••••1234')->missing('configs.0.secret_access_key'));
    }

    public function test_a_broken_connection_is_explained_and_cannot_be_activated(): void
    {
        $this->actingAs($this->admin)->post(route('settings.storage.store'), $this->r2(['bucket' => 'roto']))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'llaves no son válidas'));
        $config = StorageConfig::sole();
        $this->assertNotNull($config->last_error);

        $this->actingAs($this->admin)->post(route('settings.storage.activate', $config), ['mode' => 'new_only'])->assertSessionHas('error');
        $this->assertNull(StorageConfig::active());

        $this->actingAs($this->admin)->post(route('settings.storage.store'), $this->r2(['endpoint' => '']))->assertSessionHasErrors('endpoint');
    }

    public function test_only_one_connection_is_active_and_local_is_the_fallback(): void
    {
        $this->actingAs($this->admin)->post(route('settings.storage.store'), $this->r2());
        $this->actingAs($this->admin)->post(route('settings.storage.store'), $this->r2(['name' => 'S3', 'provider' => 's3', 'endpoint' => '', 'bucket' => 'otro']));
        [$r2, $s3] = StorageConfig::orderBy('id')->get()->all();

        $disks = app(MediaDisks::class);
        $this->assertSame(Storage::disk('public'), $disks->for(null), 'sin conexión activa: disco local');

        $this->actingAs($this->admin)->post(route('settings.storage.activate', $r2), ['mode' => 'new_only'])->assertSessionHas('success');
        $this->actingAs($this->admin)->post(route('settings.storage.activate', $s3), ['mode' => 'new_only'])->assertSessionHas('success');
        $this->assertSame([$s3->id], StorageConfig::where('is_active', true)->pluck('id')->all());
        $this->assertSame('us-east-1', $s3->fresh()->region);

        // No se elimina la activa ni una con archivos guardados.
        $this->actingAs($this->admin)->delete(route('settings.storage.destroy', $s3))->assertSessionHas('error');
        MediaFile::create(['storage_config_id' => $r2->id, 'file_path' => 'official/x.jpg', 'sha256_hash' => str_repeat('a', 64)]);
        $this->actingAs($this->admin)->delete(route('settings.storage.destroy', $r2))->assertSessionHas('error', fn ($m) => str_contains($m, '1 archivo'));

        $this->actingAs($this->admin)->post(route('settings.storage.local'), ['mode' => 'new_only'])->assertSessionHas('success');
        $this->assertNull(StorageConfig::active());
    }

    public function test_each_file_is_read_from_the_connection_it_was_saved_with(): void
    {
        $config = StorageConfig::create($this->r2(['region' => 'auto']));
        Storage::disk('bucket-crm-archivos')->put('official/received/images/ab/foto.jpg', 'EN-R2');
        Storage::disk('public')->put('official/received/images/cd/vieja.jpg', 'EN-LOCAL');

        $remote = MediaFile::create(['storage_config_id' => $config->id, 'file_path' => 'official/received/images/ab/foto.jpg', 'sha256_hash' => hash('sha256', 'EN-R2')]);
        $local = MediaFile::create(['storage_config_id' => null, 'file_path' => 'official/received/images/cd/vieja.jpg', 'sha256_hash' => hash('sha256', 'EN-LOCAL')]);

        $this->assertSame('EN-R2', $remote->contents());
        $this->assertSame('EN-LOCAL', $local->contents());
        $this->assertSame(asset('storage/official/received/images/cd/vieja.jpg'), $local->url());

        $config->update(['public_url' => 'https://archivos.midominio.com']);
        $this->assertSame('https://archivos.midominio.com/official/received/images/ab/foto.jpg', $remote->fresh()->url());
    }

    public function test_the_real_s3_disk_points_to_r2_and_signs_links_for_one_hour(): void
    {
        $config = StorageConfig::create($this->r2(['region' => 'auto', 'endpoint' => 'https://abc123.r2.cloudflarestorage.com']));
        $disk = Storage::build($config->diskConfig());
        $this->assertInstanceOf(AwsS3V3Adapter::class, $disk);
        $this->assertSame('https://abc123.r2.cloudflarestorage.com', (string) $disk->getClient()->getEndpoint());

        $url = $disk->temporaryUrl('official/a.jpg', now()->addMinutes(60));
        $this->assertStringContainsString('crm-archivos', $url);
        $this->assertStringContainsString('X-Amz-Expires=3600', $url);
        $this->assertStringContainsString('X-Amz-Signature=', $url);
    }

    public function test_media_store_registers_every_file_once_with_its_hash(): void
    {
        $a = MediaStore::putContents('JPEGDATA', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $b = MediaStore::putContents('JPEGDATA', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $c = MediaStore::putUpload(UploadedFile::fake()->createWithContent('doc.pdf', '%PDF-1.4 hola'), MediaStore::OFFICIAL, 'sending');

        $this->assertSame($a, $b);
        $this->assertSame(2, MediaFile::count());
        $file = MediaFile::where('file_path', $a)->sole();
        $this->assertNull($file->storage_config_id);
        $this->assertSame(hash('sha256', 'JPEGDATA'), $file->sha256_hash);
        $this->assertSame('image/jpeg', $file->mime_type);
        $this->assertSame(8, $file->size);
        $this->assertTrue(MediaFile::where('file_path', $c)->exists());
    }

    public function test_only_the_admin_manages_storage(): void
    {
        $supervisor = User::factory()->role('Supervisor')->create();
        $this->actingAs($supervisor)->get(route('settings.storage.index'))->assertForbidden();
        $this->actingAs($supervisor)->post(route('settings.storage.store'), $this->r2())->assertForbidden();
        $this->assertSame(0, StorageConfig::count());
    }
}
