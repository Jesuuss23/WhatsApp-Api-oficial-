<?php

namespace App\Http\Controllers;

use App\Services\Ai\AiBudget;
use App\Services\Ai\AiInsights;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Reportes → Rendimiento de la IA. */
class AiPerformanceController extends Controller
{
    public const PERIODS = [7, 30, 90];

    public function __invoke(Request $request, AiInsights $insights)
    {
        $days = in_array($request->integer('days'), self::PERIODS, true) ? $request->integer('days') : 30;

        return Inertia::render('Reports/AiPerformance', [
            'report' => $insights->report($days),
            'periods' => self::PERIODS,
            'spend' => AiBudget::summary(),
        ]);
    }
}
