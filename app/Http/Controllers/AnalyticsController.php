<?php

namespace App\Http\Controllers;

use App\Services\MetricsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AnalyticsController extends Controller
{
    private const RANGES = [7, 30, 90];

    public function __invoke(Request $request, MetricsService $metrics): Response
    {
        $user = $request->user();
        $range = (int) $request->query('range', 30);
        $range = in_array($range, self::RANGES, true) ? $range : 30;

        $today = CarbonImmutable::today();
        $from = $today->subDays($range - 1);
        $prevFrom = $from->subDays($range);
        $prevTo = $from->subDay();

        $current = $metrics->totals($user, $from, $today);
        $previous = $metrics->totals($user, $prevFrom, $prevTo);
        $daily = $metrics->daily($user, $from, $today);

        $kpis = [
            ['key' => 'volume', 'label' => 'Total Volume', 'value' => $current['volume'], 'format' => 'currency', 'change' => $metrics->change($current['volume'], $previous['volume'])],
            ['key' => 'count', 'label' => 'Entries', 'value' => $current['count'], 'format' => 'number', 'change' => $metrics->change($current['count'], $previous['count'])],
            ['key' => 'average', 'label' => 'Avg. Entry Value', 'value' => $current['average'], 'format' => 'currency', 'change' => $metrics->change($current['average'], $previous['average'])],
            ['key' => 'rate', 'label' => 'Completion Rate', 'value' => $current['rate'], 'format' => 'percent', 'change' => round($current['rate'] - $previous['rate'], 1)],
        ];

        $entries = $user->entries()
            ->whereBetween('entry_date', [$from->toDateString(), $today->toDateString()])
            ->get(['id', 'title', 'category', 'amount', 'status', 'entry_date']);

        $totalVolume = max((float) $entries->sum('amount'), 0.01);

        $byCategory = $entries->groupBy('category')->map(fn ($rows, $category) => [
            'category' => $category,
            'count' => $rows->count(),
            'volume' => round((float) $rows->sum('amount'), 2),
            'share' => round((float) $rows->sum('amount') / $totalVolume * 100, 1),
        ])->sortByDesc('volume')->values()->all();

        $top = $entries->sortByDesc('amount')->take(5)->map(fn ($e) => [
            'id' => $e->id,
            'title' => $e->title,
            'category' => $e->category,
            'amount' => (float) $e->amount,
            'status' => $e->status,
            'entry_date' => $e->entry_date->format('Y-m-d'),
        ])->values()->all();

        return Inertia::render('Admin/Analytics', [
            'range' => $range,
            'ranges' => self::RANGES,
            'kpis' => $kpis,
            'chart' => [
                'labels' => $daily['labels'],
                'series' => [
                    ['name' => 'Volume', 'data' => $daily['volume']],
                    ['name' => 'Entries', 'data' => $daily['count']],
                ],
            ],
            'byCategory' => $byCategory,
            'top' => $top,
        ]);
    }
}
