<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One admin audit-log row for GET /api/admin/actions (BE-9.6.1, backend plan §3.15,
 * decision AD6). `admin` is the public user shape (never email/phone); `meta` is the JSON
 * stored at action time. Load `admin.avatar` with the rows to avoid per-row queries.
 */
class AdminActionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'admin' => $this->admin ? new UserPublicResource($this->admin) : null,
            'action' => $this->action?->value,
            'target_type' => $this->target_type,
            'target_id' => (int) $this->target_id,
            'target_label' => $this->target_label,
            'reason' => $this->reason,
            'meta' => $this->meta,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
