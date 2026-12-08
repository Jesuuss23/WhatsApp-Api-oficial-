<?php

namespace App\Http\Controllers;

use App\Models\AiTurn;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Support\ConversationPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Tablero de inicio: indicadores del día según lo que puede ver cada usuario.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        $abilities = $user->abilities();
        $can = fn (string $a) => in_array($a, $abilities, true);
        $today = today();

        return Inertia::render('Dashboard', [
            'greeting' => $this->greeting(),
            'chat' => $can('chat') ? fn () => $this->chatStats($user, $today) : null,
            'sales' => ($can('orders') || $can('reports')) ? fn () => $this->salesStats($today) : null,
            'delivery' => $can('delivery') ? fn () => $this->deliveryStats($user->id, $today) : null,
            'waiting' => $can('chat') ? fn () => $this->waitingChats($user) : [],
            'recentOrders' => $can('orders') ? fn () => $this->recentOrders() : [],
            'aiSpend' => ($can('ai.manage') || $can('reports')) ? fn () => self::aiSpend() : null,
        ]);
    }

    /** Gasto de la IA para la tarjeta del inicio (se refresca sola cada pocos segundos). */
    public function aiSpendJson(Request $request)
    {
        $abilities = $request->user()->abilities();
        abort_unless(in_array('ai.manage', $abilities, true) || in_array('reports', $abilities, true), 403);

        return response()->json(self::aiSpend());
    }

    public static function aiSpend(): array
    {
        $summary = \App\Services\Ai\AiBudget::summary();
        $sales = Order::where('seller_type', 'ia')
            ->where('created_at', '>=', \App\Services\Ai\AiBudget::monthStart())
            ->whereNotIn('status', ['cancelado', 'rechazado'])
            ->count();

        return $summary + [
            'ai_sales_month' => $sales,
            'cost_per_sale' => $sales ? round($summary['month'] / $sales, 4) : null,
        ];
    }

    private function greeting(): string
    {
        $h = (int) now()->format('H');

        return $h < 12 ? 'Buenos días' : ($h < 19 ? 'Buenas tardes' : 'Buenas noches');
    }

    /** Cifras de los chats que el usuario puede ver: los de un número personal, solo si se lo autorizaron. */
    private function chatStats(\App\Models\User $user, Carbon $today): array
    {
        $open = Conversation::visibleTo($user)->where('estado', '!=', 'cerrada');

        return [
            'open' => (clone $open)->count(),
            'unread' => (clone $open)->where('unread_count', '>', 0)->count(),
            'with_ai' => (clone $open)->where('estado', 'bot')->count(),
            'unassigned' => (clone $open)->where('estado', '!=', 'bot')->whereNull('user_id')->count(),
            'first_response_minutes' => $this->firstResponseMinutes($user, $today),
            'ai_conversion' => $this->aiConversion($today),
        ];
    }

    /**
     * Promedio (minutos) entre el primer mensaje del cliente en el día y la
     * primera respuesta posterior (de un asesor, la IA o un flujo).
     */
    private function firstResponseMinutes(\App\Models\User $user, Carbon $today): ?float
    {
        $firsts = Message::where('direccion', 'incoming')
            ->whereIn('conversation_id', Conversation::visibleTo($user)->select('id'))
            ->where('created_at', '>=', $today)
            ->groupBy('conversation_id')
            ->select('conversation_id', DB::raw('min(created_at) as first_in'))
            ->limit(500)
            ->get();

        $waits = $firsts->map(function ($row) {
            $reply = Message::where('conversation_id', $row->conversation_id)
                ->where('direccion', 'outgoing')
                ->where('created_at', '>=', $row->first_in)
                ->min('created_at');

            return $reply ? Carbon::parse($row->first_in)->diffInSeconds(Carbon::parse($reply)) : null;
        })->filter(fn ($s) => $s !== null);

        return $waits->isEmpty() ? null : round($waits->avg() / 60, 1);
    }

    /** % de conversaciones atendidas por la IA hoy que terminaron en pedido de la IA. */
    private function aiConversion(Carbon $today): ?array
    {
        $handled = AiTurn::where('created_at', '>=', $today)->whereNotNull('conversation_id')->distinct()->pluck('conversation_id');
        if ($handled->isEmpty()) {
            return null;
        }
        $won = Order::where('seller_type', 'ia')->where('created_at', '>=', $today)
            ->whereIn('conversation_id', $handled)->distinct()->count('conversation_id');

        return ['rate' => round($won / $handled->count() * 100), 'won' => $won, 'handled' => $handled->count()];
    }

    private function salesStats(Carbon $today): array
    {
        $valid = fn ($q) => $q->whereNotIn('status', ['cancelado', 'rechazado']);
        $todayOrders = Order::where('created_at', '>=', $today)->where($valid);

        $days = collect(range(6, 0))->map(fn ($i) => $today->copy()->subDays($i));
        $byDay = Order::where('created_at', '>=', $days->first())->where($valid)
            ->get(['created_at', 'total'])
            ->groupBy(fn ($o) => $o->created_at->toDateString());

        return [
            'orders_today' => (clone $todayOrders)->count(),
            'revenue_today' => (float) (clone $todayOrders)->sum('total'),
            'ai_orders_today' => (clone $todayOrders)->where('seller_type', 'ia')->count(),
            'pending_payments' => Order::whereIn('status', ['pendiente_pago', 'pago_revision'])->count(),
            'pending_amount' => (float) Order::whereIn('status', ['pendiente_pago', 'pago_revision'])->sum('total'),
            'to_review' => Order::where('status', 'pago_revision')->count(),
            'week' => $days->map(fn ($d) => [
                'date' => $d->toDateString(),
                'label' => ucfirst($d->locale('es')->isoFormat('ddd')),
                'total' => (float) ($byDay[$d->toDateString()] ?? collect())->sum('total'),
                'orders' => ($byDay[$d->toDateString()] ?? collect())->count(),
            ])->values(),
        ];
    }

    private function deliveryStats(int $userId, Carbon $today): array
    {
        return [
            'assigned' => Order::where('repartidor_id', $userId)->where('status', 'en_ruta')->count(),
            'delivered_today' => Order::where('repartidor_id', $userId)->where('status', 'entregado')->where('delivered_at', '>=', $today)->count(),
            'ready' => Order::where('status', 'aprobado_delivery')->whereNull('repartidor_id')->count(),
        ];
    }

    /**
     * Chats cuyo último mensaje es del cliente y no los atiende la IA (más antiguos primero).
     * Los de un número personal solo aparecen a su dueño y a quienes él autorizó.
     */
    private function waitingChats(\App\Models\User $user): array
    {
        return Conversation::visibleTo($user)->with(['contact', 'messages' => fn ($q) => $q->latest('id')->limit(1)])
            ->where('estado', '!=', 'cerrada')
            ->where('estado', '!=', 'bot')
            ->where('unread_count', '>', 0)
            ->orderBy('updated_at')
            ->limit(6)
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => ConversationPresenter::contactName($c->contact),
                'last' => $c->messages->first() ? ConversationPresenter::preview($c->messages->first()) : null,
                'since' => ($c->messages->first()?->created_at ?? $c->updated_at)?->toIso8601String(),
                'unread' => (int) $c->unread_count,
            ])->all();
    }

    private function recentOrders(): array
    {
        return Order::latest()->limit(6)->get()->map(fn ($o) => [
            'id' => $o->id,
            'client_name' => $o->client_name,
            'total' => (float) $o->total,
            'status' => $o->status,
            'seller_type' => $o->seller_type,
            'created_at' => $o->created_at?->toIso8601String(),
        ])->all();
    }
}
