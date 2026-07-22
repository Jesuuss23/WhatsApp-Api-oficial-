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
        $totalSales = Order::where('status', 'entregado')->sum('total');
        $totalOrders = Order::where('status', 'entregado')->count();

        // 2. Ventas por Origen/Atribución (IA vs Asesor Humano)
        $salesBySeller = Order::where('status', 'entregado')
            ->select('seller_type', DB::raw('SUM(total) as total_amount'), DB::raw('COUNT(*) as total_orders'))
            ->groupBy('seller_type')
            ->get();

        // 3. Ranking de Asesores Humanos
        $humanSales = Order::where('status', 'entregado')
            ->where('seller_type', 'humano')
            ->whereNotNull('user_id')
            ->with('seller')
            ->select('user_id', DB::raw('SUM(total) as total_amount'), DB::raw('COUNT(*) as total_orders'))
            ->groupBy('user_id')
            ->get();

        // 4. Rendimiento por Repartidor
        $deliveryPerformance = Order::where('status', 'entregado')
            ->whereNotNull('repartidor_id')
            ->with('repartidor')
            ->select('repartidor_id', DB::raw('COUNT(*) as total_delivered'))
            ->groupBy('repartidor_id')
            ->get();

        // 5. Métrica de Alertas IA
        $alertStats = AiAlert::select('type', DB::raw('COUNT(*) as total'))
            ->groupBy('type')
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
}