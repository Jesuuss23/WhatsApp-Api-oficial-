<?php

namespace Tests\Feature\Chat;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\User;
use App\Models\WhatsAppAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Cada número oficial muestra las plantillas de su propia cuenta de WhatsApp Business. */
class TemplatesPerLineTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([
            '*/WABA1/phone_numbers*' => Http::response(['data' => [['id' => '111'], ['id' => '333']]]),
            '*/WABA1/message_templates*' => Http::response(['data' => [
                ['id' => 't1', 'name' => 'saludo_cliente', 'language' => 'es', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => []],
                ['id' => 't2', 'name' => 'en_revision', 'language' => 'es', 'category' => 'MARKETING', 'status' => 'PENDING', 'components' => []],
            ]]),
            '*/WABA2/message_templates*' => Http::response(['data' => [
                ['id' => 't9', 'name' => 'plantilla_raquel', 'language' => 'es', 'category' => 'UTILITY', 'status' => 'APPROVED', 'components' => []],
            ]]),
        ]);
        WhatsAppAccount::create(['name' => 'Canal 1', 'phone_number_id' => '111', 'business_account_id' => 'WABA1', 'access_token' => 'token-largo', 'is_active' => true, 'is_default' => true]);
        $this->user = User::factory()->role('Asesor')->create();
    }

    public function test_each_line_lists_only_the_approved_templates_of_its_business_account(): void
    {
        $main = WhatsAppAccount::where('is_default', true)->sole();
        $other = WhatsAppAccount::create(['name' => 'Raquel', 'phone_number_id' => '222', 'is_active' => true, 'is_default' => false]);
        $sameWaba = WhatsAppAccount::create(['name' => 'Canal 3', 'phone_number_id' => '333', 'is_active' => true, 'is_default' => false]);

        // La principal: solo las aprobadas.
        $this->actingAs($this->user)->getJson(route('templates.index', ['line' => $main->id]))->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.name', 'saludo_cliente');

        // Un número de otra cuenta, sin su ID de cuenta: no muestra las de la principal.
        $this->actingAs($this->user)->getJson(route('templates.index', ['line' => $other->id]))->assertStatus(422)
            ->assertJsonFragment(['error' => '«Raquel» está en otra cuenta de WhatsApp Business: escribe su WhatsApp Business Account ID en Configuración → WhatsApp para ver sus plantillas.']);

        // Con su propio ID de cuenta: sus plantillas.
        $other->update(['business_account_id' => 'WABA2']);
        $this->actingAs($this->user)->getJson(route('templates.index', ['line' => $other->id]))->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.name', 'plantilla_raquel');

        // Otro número de la misma cuenta que la principal comparte sus plantillas.
        $this->actingAs($this->user)->getJson(route('templates.index', ['line' => $sameWaba->id]))->assertOk()
            ->assertJsonPath('0.name', 'saludo_cliente');

        // Desde un chat, las de la línea por la que va.
        $contact = Contact::create(['whatsapp_id' => '51900000001']);
        $chat = Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano', 'whatsapp_account_id' => $other->id]);
        $this->actingAs($this->user)->getJson(route('templates.index', ['conversation' => $chat->id]))->assertOk()
            ->assertJsonPath('0.name', 'plantilla_raquel');
    }
}
