<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One report row for `GET /api/admin/reports` (BE-5.6.1, backend plan §3.10).
 * `related_count` is set by AdminReportController (number of reports for the same target).
 */
class AdminReportSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $ai = is_array($this->ai_report) ? $this->ai_report : [];

        return [
            'id' => $this->id,
            'reportable_type' => $this->reportable_type,
            'reportable_id' => $this->reportable_id,
            'reported_user_id' => $this->reported_user_id,
            'reporter_id' => $this->reporter_id,
            'reason' => $this->reason?->value,
            'details' => $this->details,
            'status' => $this->status?->value,
            'created_at' => $this->created_at?->toIso8601String(),
            'ai_verdict' => $ai['verdict'] ?? null,
            'ai_severity' => $ai['severity'] ?? null,
            'ai_confidence' => $ai['confidence'] ?? null,
            'ai_recommendation' => $ai['recommendation'] ?? null,
            'ai_summary' => $ai['summary'] ?? null,
            'related_count' => (int) ($this->related_count ?? 0),
            'decision' => $this->decision?->value,
            'decided_at' => $this->decided_at?->toIso8601String(),
        ];
    }
}
