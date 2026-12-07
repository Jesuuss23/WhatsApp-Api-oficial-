<?php

namespace Tests\Feature\Delivery;

use App\Models\DeliverySetting;
use App\Models\Order;
use App\Models\User;
use App\Services\Delivery\DeliveryRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Orden de paradas por calles con Google (opcional, con tope mensual). */
class GoogleRoutesTest extends TestCase
{
    use RefreshDatabase;

    private User $courier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->courier = User::factory()->role('Repartidor')->create();
        DeliverySetting::current()->update(['depot_lat' => -12.10, 'depot_lng' => -77.03]);
    }

    /** @return list<Order> */
    private function stops(): array
    {
        $contact = \App\Models\Contact::create(['whatsapp_id' => '51900000000']);
        $conversation = \App\Models\Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);

        return collect([[-12.11, -77.03], [-12.12, -77.03], [-12.13, -77.03]])->map(fn ($p, $i) => Order::create([
            'conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'client_name' => 'C'.$i, 'phone' => '51900000000', 'address' => 'x', 'district' => 'Miraflores', 'order_details' => 'x',
            'subtotal' => 10, 'delivery_cost' => 0, 'total' => 10, 'status' => 'aprobado_delivery', 'repartidor_id' => $this->courier->id,
            'delivery_lat' => $p[0], 'delivery_lng' => $p[1], 'location_source' => 'pin',
        ]))->all();
    }

    public function test_without_a_key_the_usual_order_is_kept(): void
    {
        Http::fake();
        [$a, $b, $c] = $this->stops();

        $ids = app(DeliveryRoute::class)->optimize($this->courier->id)->pluck('id')->all();

        $this->assertSame([$a->id, $b->id, $c->id], $ids);
        Http::assertNothingSent();
    }

    public function test_with_a_key_google_decides_the_order_of_the_middle_stops(): void
    {
        DeliverySetting::current()->update(['google_routes_key' => 'AIza-test', 'google_routes_monthly_limit' => 5]);
        // Google invierte las dos paradas intermedias; la última sigue como destino.
        Http::fake(['routes.googleapis.com/*' => Http::response(['routes' => [['optimizedIntermediateWaypointIndex' => [1, 0], 'distanceMeters' => 4000, 'duration' => '900s']]])]);
        [$a, $b, $c] = $this->stops();

        $ids = app(DeliveryRoute::class)->optimize($this->courier->id)->pluck('id')->all();

        $this->assertSame([$b->id, $a->id, $c->id], $ids);
        $this->assertSame([2, 1, 3], [$a->fresh()->route_position, $b->fresh()->route_position, $c->fresh()->route_position]);
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-Goog-Api-Key', 'AIza-test')
            && $r['optimizeWaypointOrder'] === true
            && $r['origin']['location']['latLng']['latitude'] == -12.10
            && count($r['intermediates']) === 2);
        $this->assertSame(1, DeliverySetting::current()->googleRoutesUsedThisMonth());
    }

    public function test_errors_and_the_monthly_cap_fall_back_to_the_usual_order(): void
    {
        DeliverySetting::current()->update(['google_routes_key' => 'AIza-test', 'google_routes_monthly_limit' => 1]);
        Http::fake(['routes.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid']], 400)]);
        [$a, $b, $c] = $this->stops();

        $this->assertSame([$a->id, $b->id, $c->id], app(DeliveryRoute::class)->optimize($this->courier->id)->pluck('id')->all());
        $this->assertSame('Google respondió 400: API key not valid', DeliverySetting::current()->google_routes_last_error);

        // Tope alcanzado: ya no se consulta a Google.
        app(DeliveryRoute::class)->optimize($this->courier->id);
        Http::assertSentCount(1);
    }

    public function test_only_the_superadmin_sets_the_key_and_it_is_never_shown(): void
    {
        $supervisor = User::factory()->role('Supervisor')->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($supervisor)->put(route('delivery.settings.update'), ['google_routes_key' => 'AIza-x'])->assertForbidden();

        $this->actingAs($admin)->put(route('delivery.settings.update'), ['google_routes_key' => 'AIza-secret', 'google_routes_monthly_limit' => 300])->assertSessionHasNoErrors();
        $this->assertSame('AIza-secret', DeliverySetting::current()->google_routes_key);

        // «••••» vuelve sin cambios: la clave se conserva.
        $this->actingAs($admin)->put(route('delivery.settings.update'), ['google_routes_key' => '••••••••', 'google_routes_monthly_limit' => 300])->assertSessionHasNoErrors();
        $this->assertSame('AIza-secret', DeliverySetting::current()->google_routes_key);

        $page = $this->actingAs($admin)->get(route('delivery.schedules'))->assertOk();
        $page->assertInertia(fn ($p) => $p->where('googleRoutes.configured', true)->where('googleRoutes.monthly_limit', 300));
        $this->assertStringNotContainsString('AIza-secret', $page->getContent());
    }
}
