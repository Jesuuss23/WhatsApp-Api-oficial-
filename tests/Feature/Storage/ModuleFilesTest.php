<?php

namespace Tests\Feature\Storage;

use App\Models\ArchivoComando;
use App\Models\Contact;
use App\Models\Flow;
use App\Models\MediaFile;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\StorageConfig;
use App\Models\StorageMigration;
use App\Models\User;
use App\Services\Storage\MediaDisks;
use App\Support\MediaStore;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Almacenamiento dinámico, PR 4: respuestas rápidas, QR de pago,
 * comprobantes, entregas, chat interno, IA y flujos usan el mismo
 * almacenamiento que el chat.
 */
class ModuleFilesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private StorageConfig $r2;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('bucket-r2-uno');
        $this->app->instance(MediaDisks::class, new class extends MediaDisks
        {
            protected function build(StorageConfig $config): Filesystem
            {
                return Storage::disk('bucket-'.$config->bucket);
            }
        });
        $this->admin = User::factory()->admin()->create();
        $this->r2 = StorageConfig::create([
            'name' => 'R2', 'provider' => 'r2', 'endpoint' => 'https://abc.r2.cloudflarestorage.com', 'region' => 'auto',
            'bucket' => 'r2-uno', 'access_key_id' => 'K', 'secret_access_key' => 'S',
        ]);
        StorageConfig::activate($this->r2);
    }

    private function bucket(): Filesystem
    {
        return Storage::disk('bucket-r2-uno');
    }

    public function test_quick_reply_files_go_to_the_active_connection_and_show_through_the_panel_link(): void
    {
        $this->actingAs($this->admin)->post(route('admin.quick-replies.files.upload'), [
            'file' => UploadedFile::fake()->image('promo.jpg'), 'tipo_archivo' => 'imagen',
        ])->assertSessionHas('success');

        $archivo = ArchivoComando::sole();
        $this->assertStringStartsWith('app/quick-replies/', $archivo->ruta_archivo);
        $this->assertTrue($this->bucket()->exists($archivo->ruta_archivo));
        $this->assertFalse(Storage::disk('public')->exists($archivo->ruta_archivo));
        $this->assertSame(route('media.file', MediaFile::where('file_path', $archivo->ruta_archivo)->value('id')), $archivo->url);

        $this->actingAs($this->admin)->delete(route('admin.quick-replies.files.destroy', $archivo->id))->assertSessionHas('success');
        $this->assertFalse($this->bucket()->exists($archivo->ruta_archivo));
    }

    public function test_a_payment_qr_shared_by_two_methods_is_kept_until_nobody_uses_it(): void
    {
        foreach (['Yape', 'Plin'] as $title) {
            $this->actingAs($this->admin)->post(route('ai-settings.payment-methods.store'), [
                'type' => 'yape', 'title' => $title, 'qr_image' => UploadedFile::fake()->createWithContent('qr.png', 'PNG-QR'),
            ])->assertSessionHas('success');
        }
        [$yape, $plin] = PaymentMethod::orderBy('id')->get()->all();
        $this->assertSame($yape->qr_image, $plin->qr_image, 'mismo contenido, un solo archivo');
        $this->assertStringStartsWith('app/payment-qr/', $yape->qr_image);
        $this->assertNotNull($yape->qr_url);

        $this->actingAs($this->admin)->delete(route('ai-settings.payment-methods.destroy', $yape->id));
        $this->assertTrue($this->bucket()->exists($plin->qr_image), 'Plin lo sigue usando');

        $this->actingAs($this->admin)->delete(route('ai-settings.payment-methods.destroy', $plin->id));
        $this->assertFalse($this->bucket()->exists($plin->qr_image));
    }

    public function test_payment_proofs_and_delivery_evidence_use_the_active_connection(): void
    {
        $contact = Contact::create(['whatsapp_id' => '51911111111']);
        $conversation = \App\Models\Conversation::create(['contact_id' => $contact->id, 'estado' => 'abierta']);
        $method = PaymentMethod::create(['type' => 'yape', 'title' => 'Yape']);
        $order = Order::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'client_name' => 'Rosa', 'phone' => '51911111111', 'address' => 'Av. 1', 'district' => 'SJL', 'order_details' => 'x', 'seller_type' => 'humano',
            'subtotal' => 10, 'total' => 10, 'status' => 'pendiente_pago', 'payment_proof_photo' => '/storage/payment_proofs/vieja.jpg']);
        Storage::disk('public')->put('payment_proofs/vieja.jpg', 'VIEJA');

        $this->actingAs($this->admin)->post(route('orders.updatePayment', $order), [
            'payment_method_id' => $method->id, 'payment_proof' => UploadedFile::fake()->image('yape.jpg'),
        ]);
        $order->refresh();
        $this->assertStringStartsWith('app/payment-proofs/', $order->payment_proof_photo);
        $this->assertTrue($this->bucket()->exists($order->payment_proof_photo));
        $this->assertFalse(Storage::disk('public')->exists('payment_proofs/vieja.jpg'), 'el comprobante reemplazado se borra (formato antiguo /storage/)');
        $this->assertSame(MediaStore::url($order->payment_proof_photo), $order->payment_proof_url);

        // Las rutas antiguas con «/storage/» se siguen mostrando bien.
        Storage::disk('public')->put('delivery_evidences/foto.jpg', 'FOTO');
        $this->assertSame(asset('storage/delivery_evidences/foto.jpg'), MediaStore::url('/storage/delivery_evidences/foto.jpg'));
        $this->assertSame('FOTO', MediaStore::get('/storage/delivery_evidences/foto.jpg'));
    }

    public function test_a_file_used_by_a_flow_node_is_never_deleted(): void
    {
        $path = MediaStore::putContents('FOLLETO', MediaStore::APP, 'flows', 'pdf');
        Flow::create(['name' => 'Bienvenida', 'draft_graph' => ['nodes' => [['id' => 'n1', 'type' => 'send_media', 'data' => ['path' => $path]]], 'edges' => []]]);

        $this->assertTrue(MediaStore::inUse($path));
        $this->assertFalse(MediaStore::release($path));
        $this->assertTrue($this->bucket()->exists($path));
    }

    public function test_old_module_files_are_registered_and_moved_by_the_migration(): void
    {
        StorageConfig::activate(null);
        Storage::disk('public')->put('payment_qr/viejo.png', 'QR-VIEJO');
        Storage::disk('public')->put('delivery_evidences/entrega.jpg', 'ENTREGA');
        Storage::disk('public')->put('internal_chat_uploads/nota.pdf', 'NOTA');
        PaymentMethod::create(['type' => 'yape', 'title' => 'Yape', 'qr_image' => 'payment_qr/viejo.png']);
        $contact = Contact::create(['whatsapp_id' => '51911111111']);
        $conversation = \App\Models\Conversation::create(['contact_id' => $contact->id, 'estado' => 'abierta']);
        Order::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'client_name' => 'Rosa', 'phone' => '51911111111', 'address' => 'Av. 1', 'district' => 'SJL', 'order_details' => 'x', 'seller_type' => 'humano',
            'subtotal' => 10, 'total' => 10, 'status' => 'entregado', 'delivery_evidence_photo' => '/storage/delivery_evidences/entrega.jpg']);
        DB::table('internal_messages')->insert(['internal_conversation_id' => DB::table('internal_conversations')->insertGetId(['created_at' => now(), 'updated_at' => now()]),
            'sender_id' => $this->admin->id, 'body' => '', 'attachment_path' => 'internal_chat_uploads/nota.pdf', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->admin)->post(route('settings.storage.activate', $this->r2), ['mode' => 'migrate'])->assertSessionHas('success');

        $migration = StorageMigration::sole();
        $this->assertSame('completed', $migration->status);
        $this->assertSame(3, $migration->moved);
        foreach (['payment_qr/viejo.png' => 'QR-VIEJO', 'delivery_evidences/entrega.jpg' => 'ENTREGA', 'internal_chat_uploads/nota.pdf' => 'NOTA'] as $path => $contents) {
            $this->assertSame($contents, $this->bucket()->get($path));
            $this->assertSame($this->r2->id, MediaFile::where('file_path', $path)->value('storage_config_id'));
        }
        app(MediaDisks::class)->forget();
        $this->assertSame('ENTREGA', MediaStore::get('/storage/delivery_evidences/entrega.jpg'));
    }
}
