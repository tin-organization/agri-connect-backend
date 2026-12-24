<?php

namespace App\Http\Controllers;

use App\Http\Requests\Moderation\StoreReportRequest;
use App\Services\Moderation\ReportService;
use Illuminate\Http\JsonResponse;

/**
 * Reports (BE-5.4, backend plan §3.10, decisions MOD1/MOD2). Routes in routes/moderation.php.
 * The reporter only ever sees the report id and status — never the AI verdict or the decision.
 */
class ReportController extends Controller
{
    /** POST /reports: report a message, listing or blog post. */
    public function store(StoreReportRequest $request, ReportService $reports): JsonResponse
    {
        $report = $reports->submit(auth()->user(), $request->validated());

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $report->id,
                'status' => $report->status->value,
            ],
        ], 201);
    }
}
