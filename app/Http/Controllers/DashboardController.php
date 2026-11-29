<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Services\MetricsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, MetricsService $metrics): Response
    {
        $user = $request->user();
        $today = CarbonImmutable::today();

        $current = $metrics->totals($user, $today->subDays(29), $today);
        $previous = $metrics->totals($user, $today->subDays(59), $today->subDays(30));

        // 14-day window feeds both the main chart and the stat-card sparklines.
        $daily = $metrics->daily($user, $today->subDays(13), $today);

        $stats = [
            [
                'key' => 'volume',
                'label' => 'Total Volume',
                'value' => $current['volume'],
                'format' => 'currency',
                'change' => $metrics->change($current['volume'], $previous['volume']),
                'trend' => $daily['volume'],
            ],
            [
                'key' => 'entries',
                'label' => 'New Entries',
                'value' => $current['count'],
                'format' => 'number',
                'change' => $metrics->change($current['count'], $previous['count']),
                'trend' => $daily['count'],
            ],
            [
                'key' => 'active',
                'label' => 'Active Items',
                'value' => $current['active'],
                'format' => 'number',
                'change' => $metrics->change($current['active'], $previous['active']),
                'trend' => $daily['active'],
            ],
            [
                'key' => 'completion',
                'label' => 'Completion Rate',
                'value' => $current['rate'],
                'format' => 'percent',
                'change' => round($current['rate'] - $previous['rate'], 1),
                'trend' => $daily['completed'],
            ],
        ];

        $breakdown = collect(['pending', 'active', 'completed'])->map(fn ($status) => [
            'key' => $status,
            'label' => ucfirst($status),
            'value' => $user->entries()->where('status', $status)->count(),
        ])->all();

        $recent = Activity::with('user:id,name')
            ->where('user_id', $user->id)
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (Activity $a) => [
                'id' => $a->id,
                'type' => $a->type,
                'description' => $a->description,
                'status' => $a->status,
                'amount' => $a->amount,
                'user' => $a->user?->name ?? 'System',
                'created_at' => $a->created_at->toIso8601String(),
            ]);

        return Inertia::render('Admin/Dashboard', [
            'stats' => $stats,
            'chart' => [
                'labels' => $daily['labels'],
                'series' => [
                    ['name' => 'Volume', 'data' => $daily['volume']],
                    ['name' => 'Entries', 'data' => $daily['count']],
                ],
            ],
            'breakdown' => $breakdown,
            'recent' => $recent,
        ]);
    }
}
