<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use App\Models\AiAlert;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ReportController extends Controller
{
    public function index()
    {
        // 1. Totales Generales
        $totalSales = (float) Order::where('status', 'entregado')->sum('total');
        $totalOrders = Order::where('status', 'entregado')->count();

        // 2. Ventas por Origen (IA vs Humano)
        $salesBySeller = Order::where('status', 'entregado')
            ->select('seller_type', DB::raw('SUM(total) as total_amount'), DB::raw('COUNT(*) as total_orders'))
            ->groupBy('seller_type')
            ->withCasts(['total_amount' => 'float', 'total_orders' => 'integer'])
            ->get();

        // 3. Ranking de Asesores Humanos
        $humanSales = Order::where('status', 'entregado')
            ->where('seller_type', 'humano')
            ->whereNotNull('user_id')
            ->with('seller')
            ->select('user_id', DB::raw('SUM(total) as total_amount'), DB::raw('COUNT(*) as total_orders'))
            ->groupBy('user_id')
            ->withCasts(['total_amount' => 'float', 'total_orders' => 'integer'])
            ->get();

        // 4. Rendimiento por Repartidor (con entregas hoy y pendientes)
        $deliveryPerformance = Order::whereNotNull('repartidor_id')
            ->select('repartidor_id')
            // Funciona en MySQL y SQLite: la fecha de hoy va como parámetro.
            ->selectRaw("SUM(CASE WHEN status = 'entregado' THEN 1 ELSE 0 END) as total_delivered")
            ->selectRaw("SUM(CASE WHEN status = 'entregado' AND DATE(delivered_at) = ? THEN 1 ELSE 0 END) as delivered_today", [today()->toDateString()])
            ->selectRaw("SUM(CASE WHEN status IN ('aprobado_delivery', 'en_ruta') THEN 1 ELSE 0 END) as pending")
            ->groupBy('repartidor_id')
            // MySQL devuelve las sumas como texto; se normalizan a números.
            ->withCasts(['total_delivered' => 'integer', 'delivered_today' => 'integer', 'pending' => 'integer'])
            ->with('repartidor')
            ->get();

        // 5. Métrica de Alertas IA
        $alertStats = AiAlert::select('type', DB::raw('COUNT(*) as total'))
            ->groupBy('type')
            ->withCasts(['total' => 'integer'])
            ->get();

        return Inertia::render('Reports/Index', [
            'metrics' => [
                'totalSales'          => $totalSales,
                'totalOrders'         => $totalOrders,
                'salesBySeller'       => $salesBySeller,
                'humanSales'          => $humanSales,
                'deliveryPerformance' => $deliveryPerformance,
                'alertStats'          => $alertStats,
            ]
        ]);
    }

    /**
     * API: Órdenes de un asesor humano específico
     */
    public function ordersBySeller(User $user)
    {
        $orders = Order::where('user_id', $user->id)
            ->where('seller_type', 'humano')
            ->where('status', 'entregado')
            ->with('contact')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn($o) => [
                'id'              => $o->id,
                'client_name'     => $o->client_name,
                'total'           => $o->total,
                'created_at'      => $o->created_at->format('d/m/Y H:i'),
                'conversation_id' => $o->conversation_id,
            ]);

        return response()->json($orders);
    }

    /**
     * API: Órdenes de un repartidor específico
     */
    public function ordersByRepartidor(User $user)
    {
        $orders = Order::where('repartidor_id', $user->id)
            ->whereIn('status', ['entregado', 'en_ruta', 'aprobado_delivery'])
            ->with('contact')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn($o) => [
                'id'          => $o->id,
                'client_name' => $o->client_name,
                'total'       => $o->total,
                'status'      => $o->status,
                'created_at'  => $o->created_at->format('d/m/Y H:i'),
            ]);

        return response()->json($orders);
    }
}