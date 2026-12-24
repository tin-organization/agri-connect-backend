<?php

namespace App\Http\Controllers;

use App\Exceptions\ModerationException;
use App\Http\Requests\Moderation\DecideReportRequest;
use App\Http\Requests\Moderation\ListAdminReportsRequest;
use App\Http\Resources\AdminReportResource;
use App\Http\Resources\AdminReportSummaryResource;
use App\Models\Report;
use App\Services\Moderation\ReportDecisionService;
use App\Services\Moderation\ReportService;
use Illuminate\Http\JsonResponse;

/**
 * Admin moderation APIs (BE-5.6.1–5.6.5, backend plan §3.10, decisions MOD3/MOD4).
 * Routes in routes/moderation.php behind `user.jwt` + `admin`.
 */
class AdminReportController extends Controller
{
    /** GET /api/admin/reports?status=&type=&verdict=&per_page=&page= */
    public function index(ListAdminReportsRequest $request): JsonResponse
    {
        $default = (int) config('moderation.admin_reports.per_page');
        $max = (int) config('moderation.admin_reports.max_per_page');
        $filters = $request->validated();
        $perPage = max(1, min((int) ($filters['per_page'] ?? $default), $max));
        $page = (int) ($filters['page'] ?? 1);

        $query = Report::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['type'])) {
            $query->where('reportable_type', $filters['type']);
        }
        if (! empty($filters['verdict'])) {
            $query->where('ai_report->verdict', $filters['verdict']);
        }

        $reports = $query->paginate($perPage, ['*'], 'page', $page);
        $this->attachRelatedCounts($reports->getCollection());

        return response()->json([
            'success' => true,
            'data' => AdminReportSummaryResource::collection($reports->getCollection()),
            'pagination' => [
                'current_page' => $reports->currentPage(),
                'per_page' => $reports->perPage(),
                'total' => $reports->total(),
                'last_page' => $reports->lastPage(),
            ],
        ]);
    }

    /** GET /api/admin/reports/{id} */
    public function show(int $id): JsonResponse
    {
        return $this->detailResponse($this->findDetail($id));
    }

    /** POST /api/admin/reports/{id}/decision */
    public function decision(int $id, DecideReportRequest $request, ReportDecisionService $decisions): JsonResponse
    {
        $report = $decisions->decide($id, auth()->user(), $request->validated());

        return $this->detailResponse($this->findDetail($report->id));
    }

    /** POST /api/admin/reports/{id}/recheck */
    public function recheck(int $id, ReportService $reports): JsonResponse
    {
        $report = Report::query()->find($id);

        if (! $report) {
            throw $this->notFound();
        }

        $reports->recheck($report);

        return $this->detailResponse($this->findDetail($report->id));
    }

    private function detailResponse(Report $report): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => new AdminReportResource($report),
        ]);
    }

    private function findDetail(int $id): Report
    {
        $report = Report::query()
            ->with(['reporter.avatar', 'reportedUser.avatar', 'decidedBy.avatar'])
            ->find($id);

        if (! $report) {
            throw $this->notFound();
        }

        $report->setAttribute('related_count', Report::query()
            ->where('reportable_type', $report->reportable_type)
            ->where('reportable_id', $report->reportable_id)
            ->count());

        return $report;
    }

    /** Adds `related_count` (reports on the same target) to every row of a page in one query. */
    private function attachRelatedCounts($reports): void
    {
        if ($reports->isEmpty()) {
            return;
        }

        $counts = Report::query()
            ->selectRaw('reportable_type, reportable_id, COUNT(*) as total')
            ->where(function ($query) use ($reports) {
                foreach ($reports as $report) {
                    $query->orWhere(function ($pair) use ($report) {
                        $pair->where('reportable_type', $report->reportable_type)
                            ->where('reportable_id', $report->reportable_id);
                    });
                }
            })
            ->groupBy('reportable_type', 'reportable_id')
            ->get()
            ->mapWithKeys(fn ($row) => [
                $row->reportable_type.':'.$row->reportable_id => (int) $row->total,
            ]);

        foreach ($reports as $report) {
            $report->setAttribute('related_count', $counts[$report->reportable_type.':'.$report->reportable_id] ?? 0);
        }
    }

    private function notFound(): ModerationException
    {
        return new ModerationException('Report not found.', 404, 'REPORT_NOT_FOUND');
    }
}
