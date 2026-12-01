<?php

namespace Tests\Feature\Integrations;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** El formato de datos de las integraciones se ve dentro del panel. */
class IntegrationDocsTest extends TestCase
{
    use RefreshDatabase;

    public function test_orders_format_shows_the_payload_the_system_really_sends(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/settings/integrations/pedidos')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Settings/IntegrationDocs')
                ->where('endpoints.0.direction', 'out')
                ->where('endpoints.0.body.event', 'order.confirmed')
                ->where('endpoints.0.body.order.customer.name', 'Rosa Quispe')
                ->where('endpoints.0.body.order.payment.type', 'yape')
                ->has('endpoints.0.body.order.items', 1)
                ->where('endpoints.1.url', route('webhooks.orders'))
                ->where('html', fn ($html) => str_contains($html, '<h3>Firma</h3>') && str_contains($html, 'X-Crm-Signature')));
    }

    public function test_catalog_format_and_download(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/settings/integrations/catalogo')->assertOk()
            ->assertInertia(fn ($page) => $page->where('endpoints.1.body.event', 'products.upsert')->has('endpoints.1.body.items'));

        $this->actingAs($admin)->get('/settings/integrations/pedidos/download')->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="contrato-pedidos.md"')
            ->assertSee('# Contrato de pedidos', false);

        $this->actingAs($admin)->get('/settings/integrations/otro')->assertNotFound();
    }

    public function test_only_who_manages_integrations_can_see_it(): void
    {
        $this->actingAs(User::factory()->role('Asesor')->create())->get('/settings/integrations/pedidos')->assertForbidden();
    }
}
