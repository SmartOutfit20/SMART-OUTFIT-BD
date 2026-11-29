<?php

namespace App\Services;

use App\Models\Entry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Small aggregation helpers for the dashboard / analytics screens.
 * Grouping is done in PHP on a narrow column set so the code stays
 * database-agnostic (SQLite, MySQL, Postgres) without raw date SQL.
 */
class MetricsService
{
    /**
     * Daily buckets between two dates (inclusive).
     *
     * @return array{dates: list<string>, labels: list<string>, volume: list<float>, count: list<int>, completed: list<int>, active: list<int>}
     */
    public function daily(User $user, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->rows($user, $from, $to)->groupBy(fn (Entry $e) => $e->entry_date->format('Y-m-d'));

        $out = ['dates' => [], 'labels' => [], 'volume' => [], 'count' => [], 'completed' => [], 'active' => []];

        for ($day = $from->startOfDay(); $day->lte($to); $day = $day->addDay()) {
            $key = $day->format('Y-m-d');
            $bucket = $rows->get($key, collect());

            $out['dates'][] = $key;
            $out['labels'][] = $day->format('M j');
            $out['volume'][] = round((float) $bucket->sum('amount'), 2);
            $out['count'][] = $bucket->count();
            $out['completed'][] = $bucket->where('status', 'completed')->count();
            $out['active'][] = $bucket->where('status', 'active')->count();
        }

        return $out;
    }

    /**
     * Totals for a period.
     *
     * @return array{volume: float, count: int, active: int, completed: int, rate: float, average: float}
     */
    public function totals(User $user, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->rows($user, $from, $to);
        $count = $rows->count();
        $completed = $rows->where('status', 'completed')->count();
        $volume = (float) $rows->sum('amount');

        return [
            'volume' => round($volume, 2),
            'count' => $count,
            'active' => $rows->where('status', 'active')->count(),
            'completed' => $completed,
            'rate' => $count > 0 ? round($completed / $count * 100, 1) : 0.0,
            'average' => $count > 0 ? round($volume / $count, 2) : 0.0,
        ];
    }

    /** Percentage change, safe for a zero baseline. */
    public function change(float|int $current, float|int $previous): float
    {
        if ($previous == 0) {
            return $current > 0 ? 100.0 : 0.0;
        }

        return round(($current - $previous) / abs($previous) * 100, 1);
    }

    /** @return Collection<int, Entry> */
    private function rows(User $user, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $user->entries()
            ->whereBetween('entry_date', [$from->startOfDay()->toDateString(), $to->endOfDay()->toDateString()])
            ->get(['id', 'entry_date', 'amount', 'status', 'category', 'title']);
    }
}
