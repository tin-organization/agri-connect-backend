<?php

namespace App\Jobs;

use App\Enums\ReportStatus;
use App\Models\Report;
use App\Services\Moderation\AiReviewService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Runs the AI moderation check for a report (BE-5.5, backend plan §3.10, decision MOD2).
 *
 * Retries up to 3 times with a 30 s backoff. If the check throws on every attempt Laravel calls
 * `failed()`, which marks the report `ai_failed` only if it is still `pending_ai`. A result that
 * arrives after the report was resolved (or checked again) is discarded by the conditional update.
 */
class ReviewReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 45;

    public function __construct(public readonly int $reportId)
    {
    }

    public function handle(AiReviewService $ai): void
    {
        $report = Report::query()->find($this->reportId);

        if (! $report || $report->status !== ReportStatus::PENDING_AI) {
            return;
        }

        $aiReport = $ai->review($report);

        // Conditional update: nothing is written if the report changed while the AI was thinking.
        Report::query()
            ->whereKey($report->id)
            ->where('status', ReportStatus::PENDING_AI->value)
            ->update([
                'status' => ReportStatus::AI_REVIEWED->value,
                'ai_report' => json_encode($aiReport, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'ai_model' => (string) config('moderation.ai.model'),
                'ai_checked_at' => now(),
            ]);
    }

    /** Called by the queue after the last failed attempt (MOD2: failure → `ai_failed`). */
    public function failed(Throwable $exception): void
    {
        Report::query()
            ->whereKey($this->reportId)
            ->where('status', ReportStatus::PENDING_AI->value)
            ->update(['status' => ReportStatus::AI_FAILED->value]);
    }
}
