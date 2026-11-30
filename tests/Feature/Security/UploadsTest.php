<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UploadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejects_dangerous_file_types(): void
    {
        Storage::fake('public');
        $asesor = User::factory()->role('Asesor')->create();

        foreach (['shell.php' => "<?php echo 'x';", 'page.html' => '<script>alert(1)</script>'] as $name => $content) {
            $this->actingAs($asesor)
                ->postJson('/api/media/upload', ['file' => UploadedFile::fake()->createWithContent($name, $content)])
                ->assertUnprocessable();
        }

        $this->assertEmpty(Storage::disk('public')->allFiles());
    }

    public function test_accepts_images(): void
    {
        Storage::fake('public');
        $asesor = User::factory()->role('Asesor')->create();

        $this->actingAs($asesor)
            ->postJson('/api/media/upload', ['file' => UploadedFile::fake()->image('foto.jpg')])
            ->assertOk();
    }
}
