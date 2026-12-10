<?php

namespace Tests\Feature;

use App\Models\AgentDailyMetric;
use App\Models\Audit;
use App\Models\Call;
use App\Models\CashSettlement;
use App\Models\DailyConversationSummary;
use App\Models\DeliveryRun;
use App\Models\Message;
use App\Models\Order;
use App\Models\PeriodSummary;
use App\Models\PersonalAccount;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PopulateShowcaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_needs_products_first(): void
    {
        $this->artisan('crm:poblar', ['--force' => true, '--dias' => 14])
            ->expectsOutputToContain('Primero carga los productos')
            ->assertFailed();
    }

    public function test_it_fills_operation_data_without_touching_products_or_evolution(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-10 17:30', 'America/Lima'));
        foreach ([['Pollo entero', 'kilo', 12.5], ['Aceituna Deshuesada', 'kilo', 30], ['Huevos x 30', 'unidad', 16]] as $i => [$name, $unit, $price]) {
            Product::create(['nombre' => $name, 'unidad' => $unit, 'precio' => $price, 'activo' => true, 'sku' => 'P-'.$i, 'estado' => 'activo', 'unidad_medida' => $unit === 'kilo' ? 'kg' : 'unidad']);
        }
        $products = Product::orderBy('id')->get()->toArray();

        $this->artisan('crm:poblar', ['--force' => true, '--dias' => 20, '--dominio' => 'mitienda.pe'])->assertSuccessful();

        $this->assertSame($products, Product::orderBy('id')->get()->toArray());
        $this->assertSame(0, PersonalAccount::count());
        $this->assertSame(0, Message::whereNotNull('personal_account_id')->count());

        $this->assertSame(7, User::where('email', 'like', '%@mitienda.pe')->whereHas('rol', fn ($q) => $q->where('nombre', 'Asesor'))->count());
        $this->assertNotNull(User::where('email', 'carla.mendoza@mitienda.pe')->value('chat_shift'));
        $this->assertGreaterThan(500, Message::count());
        $this->assertGreaterThan(50, Order::count());
        $this->assertTrue(Order::where('status', 'entregado')->exists());
        $this->assertTrue(DeliveryRun::where('status', 'completed')->exists());
        $this->assertTrue(CashSettlement::exists());
        $this->assertGreaterThan(50, Call::count());

        // Métricas por operador con perfiles distintos: Carla responde más rápido que Diego.
        $carla = User::where('email', 'carla.mendoza@mitienda.pe')->value('id');
        $diego = User::where('email', 'diego.huaman@mitienda.pe')->value('id');
        $avg = fn ($id) => AgentDailyMetric::where('user_id', $id)->avg('first_response_avg');
        $this->assertGreaterThan(0, AgentDailyMetric::where('user_id', $carla)->sum('chats_attended'));
        $this->assertLessThan($avg($diego), $avg($carla));
        $this->assertSame(0, DailyConversationSummary::where('ai_status', 'pending')->count());
        $this->assertTrue(DailyConversationSummary::where('sentiment', 'negativo')->exists());
        $this->assertTrue(PeriodSummary::where('period', 'week')->whereNotNull('summary')->exists());

        $this->assertSame(1, Audit::where('status', 'open')->count());
        $this->assertTrue(Audit::where('status', 'closed')->whereNotNull('operators_review')->exists());

        // Las pantallas principales abren con estos datos.
        $boss = User::factory()->admin()->create();
        foreach (['dashboard', 'reports.summaries.index', 'audits.index', 'orders.index'] as $route) {
            $this->actingAs($boss)->get(route($route))->assertOk();
        }
    }
}
