<?php

namespace Tests\Feature\Storage;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MediaFile;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\StorageConfig;
use App\Models\User;
use App\Services\Storage\MediaDisks;
use App\Services\WhatsApp\MediaConverter;
use App\Support\MediaStore;
use App\Support\MessagePresenter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Almacenamiento dinámico, PR 2: el chat guarda en la conexión activa y lee
 * cada archivo desde la conexión con la que se guardó.
 */
class RemoteMediaTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        Storage::fake('public');
        Storage::fake('bucket-r2-uno');
        Storage::fake('bucket-r2-dos');
        config(['services.whatsapp.token' => 'token-de-prueba-largo', 'services.whatsapp.phone_number_id' => '123']);
        // Sin red: cada bucket es un disco falso propio.
        $this->app->instance(MediaDisks::class, new class extends MediaDisks
        {
            protected function build(StorageConfig $config): Filesystem
            {
                return Storage::disk('bucket-'.$config->bucket);
            }
        });
        $this->agent = User::factory()->admin()->create();
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);
        $this->conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'abierta']);
    }

    private function connection(string $bucket, bool $active = true, ?string $publicUrl = null): StorageConfig
    {
        $config = StorageConfig::create([
            'name' => $bucket, 'provider' => 'r2', 'endpoint' => 'https://abc.r2.cloudflarestorage.com', 'region' => 'auto',
            'bucket' => $bucket, 'access_key_id' => 'K', 'secret_access_key' => 'S', 'public_url' => $publicUrl,
        ]);
        if ($active) {
            StorageConfig::activate($config);
        }

        return $config;
    }

    private function messageWith(string $path, string $type = 'image'): Message
    {
        $message = Message::create([
            'conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id,
            'direccion' => 'incoming', 'tipo' => $type, 'estado' => 'delivered', 'texto_cuerpo' => 'Mira',
        ]);
        MessageAttachment::create(['message_id' => $message->id, 'ruta_archivo' => $path, 'mime_type' => 'image/jpeg', 'nombre_original' => 'foto.jpg']);

        return $message->load('attachments');
    }

    public function test_new_files_go_to_the_active_connection_and_old_ones_keep_working_after_switching(): void
    {
        Storage::disk('public')->put('official/received/images/zz/vieja.jpg', 'ANTES');
        $one = $this->connection('r2-uno');
        $first = MediaStore::putContents('PRIMERA', MediaStore::OFFICIAL, 'received/images', 'jpg');

        $this->assertTrue(Storage::disk('bucket-r2-uno')->exists($first));
        $this->assertFalse(Storage::disk('public')->exists($first), 'no queda en el disco local');
        $this->assertSame($one->id, MediaFile::where('file_path', $first)->value('storage_config_id'));

        $two = $this->connection('r2-dos');
        $second = MediaStore::putContents('SEGUNDA', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $this->assertTrue(Storage::disk('bucket-r2-dos')->exists($second));

        // Cada archivo se lee desde donde se guardó, también los antiguos sin registro.
        $this->assertSame('PRIMERA', MediaStore::get($first));
        $this->assertSame('SEGUNDA', MediaStore::get($second));
        $this->assertSame('ANTES', MediaStore::get('official/received/images/zz/vieja.jpg'));
        $this->assertSame(asset('storage/official/received/images/zz/vieja.jpg'), MediaStore::url('official/received/images/zz/vieja.jpg'));

        // El mismo contenido otra vez no se sube a la conexión nueva: se reutiliza el de la anterior.
        $again = MediaStore::putContents('PRIMERA', MediaStore::OFFICIAL, 'sending', 'jpg');
        $this->assertSame($first, $again);
        $this->assertSame([], Storage::disk('bucket-r2-dos')->files('official/sending', true));
        $this->assertSame(2, MediaFile::count());
    }

    public function test_the_chat_shows_private_files_through_a_link_that_never_expires_in_the_panel(): void
    {
        $this->connection('r2-uno');
        $path = MediaStore::putContents('JPEGDATA', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $file = MediaFile::where('file_path', $path)->sole();

        $url = MessagePresenter::toArray($this->messageWith($path))['attachment']['url'];
        $this->assertSame(route('media.file', $file), $url);

        $this->actingAs($this->agent)->get($url)->assertRedirect()
            ->assertRedirectContains('expiration=');
        $this->app['auth']->guard('web')->logout();
        $this->get(route('media.file', $file))->assertRedirect(route('login'));

        // Con dominio público, el enlace es directo.
        $file->storageConfig->update(['public_url' => 'https://archivos.midominio.com']);
        app(MediaDisks::class)->forget();
        $this->assertSame("https://archivos.midominio.com/{$path}", MediaStore::url($path));
    }

    public function test_meta_receives_a_signed_link_for_one_hour_when_sending_from_a_private_bucket(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
        $this->connection('r2-uno');
        $path = MediaStore::putContents('JPEGDATA', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $photo = $this->messageWith($path);
        $target = Contact::create(['whatsapp_id' => '51922222222']);

        $this->travelTo(now()->startOfMinute());
        $this->actingAs($this->agent)->postJson(route('chat.forward', $this->conversation->id), ['message_id' => $photo->id, 'target_contact_ids' => [$target->id]])
            ->assertOk()->assertJson(['sent' => 1]);

        Http::assertSent(function (Request $r) use ($path) {
            $link = $r['image']['link'] ?? '';

            return str_contains($link, $path) && str_contains($link, 'expiration='.now()->addHour()->getTimestamp());
        });
        $this->assertSame([$path], Storage::disk('bucket-r2-uno')->allFiles(), 'el reenvío no copia el archivo');
    }

    public function test_ffmpeg_converts_a_file_from_the_bucket_through_temporary_files_that_are_cleaned_up(): void
    {
        $this->connection('r2-uno');
        $webm = sys_get_temp_dir().'/prueba-'.uniqid().'.webm';
        exec('ffmpeg -loglevel error -f lavfi -i anullsrc=r=48000:cl=mono -t 0.3 -c:a libopus '.escapeshellarg($webm).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $path = MediaStore::putContents(file_get_contents($webm), MediaStore::OFFICIAL, 'sending', 'webm');
        @unlink($webm);
        $before = glob(sys_get_temp_dir().'/crm-*') ?: [];

        [$converted, $mime] = app(MediaConverter::class)->prepare('audio', $path, 'audio/webm');

        $this->assertSame(preg_replace('/\.webm$/', '.ogg', $path), $converted);
        $this->assertSame('audio/ogg', $mime);
        $this->assertTrue(Storage::disk('bucket-r2-uno')->exists($converted), 'el resultado queda en el bucket');
        $this->assertTrue(Storage::disk('bucket-r2-uno')->exists($path), 'el original sigue');
        $this->assertSame('audio/ogg', MediaFile::where('file_path', $converted)->value('mime_type'));
        $this->assertSame($before, glob(sys_get_temp_dir().'/crm-*') ?: [], 'no quedan archivos temporales');
        $this->assertFalse(Storage::disk('public')->exists($converted));
    }

    public function test_local_path_helper_downloads_and_always_deletes_the_temporary_copy(): void
    {
        $this->connection('r2-uno');
        $path = MediaStore::putContents('AUDIO', MediaStore::OFFICIAL, 'received/audios', 'ogg');

        $seen = MediaStore::withLocalPath($path, function (string $local) {
            $this->assertSame('AUDIO', file_get_contents($local));

            return $local;
        });
        $this->assertFileDoesNotExist($seen);

        try {
            MediaStore::withLocalPath($path, function (string $local) use (&$seen) {
                $seen = $local;
                throw new \RuntimeException('falló la transcripción');
            });
        } catch (\RuntimeException) {
        }
        $this->assertFileDoesNotExist($seen, 'también se borra si algo falla');
    }

    public function test_deleting_a_message_keeps_a_file_other_chats_still_use(): void
    {
        $this->connection('r2-uno');
        $path = MediaStore::putContents('JPEGDATA', MediaStore::OFFICIAL, 'received/images', 'jpg');
        $a = $this->messageWith($path)->attachments->first();
        $b = $this->messageWith($path)->attachments->first();

        $this->actingAs($this->agent)->postJson(route('files.destroy'), ['ids' => [$a->id]])->assertOk();
        $this->assertTrue(Storage::disk('bucket-r2-uno')->exists($path), 'otro mensaje lo usa');

        $this->actingAs($this->agent)->postJson(route('files.destroy'), ['ids' => [$b->id]])->assertOk();
        $this->assertFalse(Storage::disk('bucket-r2-uno')->exists($path));
        $this->assertSame(0, MediaFile::count());
    }

    public function test_sending_a_gallery_file_by_its_panel_link_works_for_every_kind_of_link(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.Y']]])]);
        $this->connection('r2-uno');
        $path = MediaStore::putContents('JPEGDATA', MediaStore::OFFICIAL, 'gallery/images', 'jpg');
        Storage::disk('public')->put('official/gallery/images/aa/local.jpg', 'LOCAL');

        $this->assertSame($path, MediaStore::pathFromUrl(MediaStore::url($path)));
        $this->assertSame('official/gallery/images/aa/local.jpg', MediaStore::pathFromUrl(asset('storage/official/gallery/images/aa/local.jpg')));
        $this->assertNull(MediaStore::pathFromUrl('https://otro-sitio.com/x.jpg'));
        $this->assertNull(MediaStore::pathFromUrl(asset('storage/../.env')));

        $this->actingAs($this->agent)->postJson(route('chat.send', $this->conversation->id), ['file_url' => MediaStore::url($path), 'tipo' => 'image'])->assertSuccessful();
        $this->assertSame($path, MessageAttachment::latest('id')->value('ruta_archivo'));
    }

    public function test_existing_local_files_can_be_registered_with_their_hash(): void
    {
        Storage::disk('public')->put('chat/antigua.jpg', 'VIEJA');
        $this->messageWith('chat/antigua.jpg');
        $this->messageWith('chat/no-existe.jpg');

        $this->artisan('media:register')->expectsOutputToContain('Registrados: 1')->assertSuccessful();
        $file = MediaFile::sole();
        $this->assertSame('chat/antigua.jpg', $file->file_path);
        $this->assertNull($file->storage_config_id);
        $this->assertSame(hash('sha256', 'VIEJA'), $file->sha256_hash);

        $this->artisan('media:register')->expectsOutputToContain('Registrados: 0')->assertSuccessful();
    }
}
