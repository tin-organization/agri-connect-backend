<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Full report for admins: `GET /api/admin/reports/{id}`, decision and recheck responses
 * (BE-5.6, backend plan §3.10). Load `reporter.avatar`, `reportedUser.avatar`,
 * `decidedBy.avatar` first. `related_count` is set by AdminReportController.
 * Users are returned only through UserPublicResource (never raw email/phone/NID).
 */
class AdminReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reporter_id' => $this->reporter_id,
            'reportable_type' => $this->reportable_type,
            'reportable_id' => $this->reportable_id,
            'reported_user_id' => $this->reported_user_id,
            'reason' => $this->reason?->value,
            'details' => $this->details,
            'status' => $this->status?->value,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'ai_model' => $this->ai_model,
            'ai_checked_at' => $this->ai_checked_at?->toIso8601String(),
            'decision' => $this->decision?->value,
            'decision_note' => $this->decision_note,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'snapshot' => $this->snapshot,
            'ai_report' => $this->ai_report,
            'reporter' => $this->reporter ? new UserPublicResource($this->reporter) : null,
            'reported_user' => $this->reportedUser ? new UserPublicResource($this->reportedUser) : null,
            'decided_by' => $this->decidedBy ? new UserPublicResource($this->decidedBy) : null,
            'related_count' => (int) ($this->related_count ?? 0),
        ];
    }
}
