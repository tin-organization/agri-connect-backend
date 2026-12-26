<?php

namespace App\Services\Admin;

use App\Enums\ReportStatus;
use App\Http\Resources\AdminReportSummaryResource;
use App\Http\Resources\AdminUserResource;
use App\Models\Report;
use App\Models\User;
use App\Services\Moderation\RelatedReportCounter;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Data for GET /api/admin/stats (BE-9.2, backend plan §3.15, decision AD2).
 *
 * Owner decisions (2026-12-26):
 * - the "30-day" window is the last `admin.stats_days` calendar days inclusive of today in the
 *   app timezone, ending now, so summary `*_30d` counts equal the sum of their series;
 * - `queue` = { jobs_pending, jobs_failed, pending_ai, ai_failed, needs_attention,
 *   oldest_pending_ai_at } (`needs_attention` = pending_ai + ai_failed);
 * - `recent.reports` = latest 5 AdminReportSummaryResource with `related_count` computed,
 *   `recent.users` = newest 5 AdminUserResource with their counts loaded.
 *
 * Batched aggregate queries per section (shared DB is slow per round trip; no per-row queries).
 */
class StatsService
{
    public function __construct(private readonly RelatedReportCounter $relatedReports)
    {
    }

    /**
     * @return array{
     *     summary: array<string, mixed>,
     *     series: array<string, list<array{date: string, count: int}>>,
     *     queue: array<string, mixed>,
     *     recent: array<string, mixed>
     * }
     */
    public function dashboard(): array
    {
        $days = max(1, (int) config('admin.stats_days'));
        $now = now();
        $today = $now->copy()->startOfDay();
        $start = $today->copy()->subDays($days - 1);

        $userCounts = $this->userCounts($start, $now);
        $reportCounts = $this->reportCounts($start, $now);
        $contentCounts = $this->contentCounts();
        $revealCounts = $this->contactRevealCounts($start, $now);
        $jobCounts = $this->jobCounts();

        $summary = [
            'users_total' => $userCounts['total'],
            'users_new_30d' => $userCounts['new'],
            'users_active_30d' => $userCounts['active'],
            'produce_total' => $contentCounts['produce'],
            'equipment_total' => $contentCounts['equipment'],
            'blog_total' => $contentCounts['blog'],
            'suspended_total' => $userCounts['suspended'],
            'reports' => [
                'pending_ai' => $reportCounts['pending_ai'],
                'ai_reviewed' => $reportCounts['ai_reviewed'],
                'ai_failed' => $reportCounts['ai_failed'],
                'resolved' => $reportCounts['resolved'],
            ],
            'reports_resolved_30d' => $reportCounts['resolved_in_window'],
            'contact_reveals_total' => $revealCounts['total'],
            'contact_reveals_30d' => $revealCounts['in_window'],
            'jobs_pending' => $jobCounts['pending'],
            'jobs_failed' => $jobCounts['failed'],
        ];

        $dates = $this->dates($start, $today);
        $resolvedOnly = fn (Builder $query) => $query->where('status', ReportStatus::RESOLVED->value);
        $series = [
            'users' => $this->dailySeries('users', 'created_at', $dates, $start, $now),
            'produce' => $this->dailySeries('produce', 'created_at', $dates, $start, $now),
            'equipment' => $this->dailySeries('equipment', 'created_at', $dates, $start, $now),
            'blog' => $this->dailySeries('blogs', 'created_at', $dates, $start, $now),
            'reports_created' => $this->dailySeries('reports', 'created_at', $dates, $start, $now),
            'reports_resolved' => $this->dailySeries('reports', 'decided_at', $dates, $start, $now, $resolvedOnly),
            'contact_reveals' => $this->dailySeries('contact_reveals', 'created_at', $dates, $start, $now),
        ];

        $queue = [
            'jobs_pending' => $jobCounts['pending'],
            'jobs_failed' => $jobCounts['failed'],
            'pending_ai' => $reportCounts['pending_ai'],
            'ai_failed' => $reportCounts['ai_failed'],
            'needs_attention' => $reportCounts['pending_ai'] + $reportCounts['ai_failed'],
            'oldest_pending_ai_at' => $reportCounts['pending_ai'] > 0
                ? Report::query()
                    ->where('status', ReportStatus::PENDING_AI->value)
                    ->oldest('created_at')
                    ->oldest('id')
                    ->first(['id', 'created_at'])
                    ?->created_at
                    ?->toIso8601String()
                : null,
        ];

        $recentReports = Report::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();
        $this->relatedReports->attach($recentReports);

        $recentUsers = User::query()
            ->with('avatar')
            ->withCount(AdminUserResource::COUNT_RELATIONS)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return [
            'summary' => $summary,
            'series' => $series,
            'queue' => $queue,
            'recent' => [
                'reports' => AdminReportSummaryResource::collection($recentReports),
                'users' => AdminUserResource::collection($recentUsers),
            ],
        ];
    }

    /** @return list<string> */
    private function dates(CarbonInterface $start, CarbonInterface $today): array
    {
        $dates = [];

        for ($day = $start->copy(); $day->lte($today); $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /** @return array{total: int, new: int, active: int, suspended: int} */
    private function userCounts(CarbonInterface $start, CarbonInterface $now): array
    {
        $row = DB::table('users')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as new_in_window', [$start, $now])
            ->selectRaw('SUM(CASE WHEN last_active_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as active_in_window', [$start, $now])
            ->selectRaw('SUM(CASE WHEN suspended_at IS NOT NULL THEN 1 ELSE 0 END) as suspended')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'new' => (int) ($row->new_in_window ?? 0),
            'active' => (int) ($row->active_in_window ?? 0),
            'suspended' => (int) ($row->suspended ?? 0),
        ];
    }

    /** @return array{pending_ai: int, ai_reviewed: int, ai_failed: int, resolved: int, resolved_in_window: int} */
    private function reportCounts(CarbonInterface $start, CarbonInterface $now): array
    {
        $row = DB::table('reports')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_ai', [ReportStatus::PENDING_AI->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as ai_reviewed', [ReportStatus::AI_REVIEWED->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as ai_failed', [ReportStatus::AI_FAILED->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as resolved', [ReportStatus::RESOLVED->value])
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND decided_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as resolved_in_window',
                [ReportStatus::RESOLVED->value, $start, $now],
            )
            ->first();

        return [
            'pending_ai' => (int) ($row->pending_ai ?? 0),
            'ai_reviewed' => (int) ($row->ai_reviewed ?? 0),
            'ai_failed' => (int) ($row->ai_failed ?? 0),
            'resolved' => (int) ($row->resolved ?? 0),
            'resolved_in_window' => (int) ($row->resolved_in_window ?? 0),
        ];
    }

    /** @return array{produce: int, equipment: int, blog: int} */
    private function contentCounts(): array
    {
        $row = DB::selectOne(
            'SELECT (SELECT COUNT(*) FROM produce) AS produce_total, '
            .'(SELECT COUNT(*) FROM equipment) AS equipment_total, '
            .'(SELECT COUNT(*) FROM blogs) AS blog_total'
        );

        return [
            'produce' => (int) ($row->produce_total ?? 0),
            'equipment' => (int) ($row->equipment_total ?? 0),
            'blog' => (int) ($row->blog_total ?? 0),
        ];
    }

    /** @return array{total: int, in_window: int} */
    private function contactRevealCounts(CarbonInterface $start, CarbonInterface $now): array
    {
        $row = DB::table('contact_reveals')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as in_window', [$start, $now])
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'in_window' => (int) ($row->in_window ?? 0),
        ];
    }

    /** @return array{pending: int, failed: int} */
    private function jobCounts(): array
    {
        $row = DB::selectOne(
            'SELECT (SELECT COUNT(*) FROM jobs) AS pending, (SELECT COUNT(*) FROM failed_jobs) AS failed'
        );

        return [
            'pending' => (int) ($row->pending ?? 0),
            'failed' => (int) ($row->failed ?? 0),
        ];
    }

    /**
     * Zero-filled daily counts for one table/date column inside the window.
     *
     * @param  list<string>  $dates
     * @param  (callable(Builder): void)|null  $scope
     * @return list<array{date: string, count: int}>
     */
    private function dailySeries(
        string $table,
        string $dateColumn,
        array $dates,
        CarbonInterface $start,
        CarbonInterface $end,
        ?callable $scope = null,
    ): array {
        $expression = $this->dayExpression($dateColumn);

        $query = DB::table($table)
            ->selectRaw("{$expression} as day, COUNT(*) as total")
            ->where($dateColumn, '>=', $start)
            ->where($dateColumn, '<=', $end);

        if ($scope !== null) {
            $scope($query);
        }

        $counts = $query->groupByRaw($expression)->pluck('total', 'day');

        return array_map(fn (string $date) => [
            'date' => $date,
            'count' => (int) ($counts[$date] ?? 0),
        ], $dates);
    }

    /** SQL date grouping that works on SQLite (tests) and Postgres (production). */
    private function dayExpression(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => "to_char({$column}, 'YYYY-MM-DD')",
            'sqlite' => "strftime('%Y-%m-%d', {$column})",
            default => "DATE({$column})",
        };
    }
}
