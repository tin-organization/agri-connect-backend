<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A user as admins see them (BE-9.1, backend plan §3.15, decision AD1): the public fields plus
 * email, phone, masked NID, role, suspension and activity times, and the counts loaded with
 * `withCount` (produces, equipment, blogs, reportsFiled, reportsAgainst, contactRevealsGiven,
 * contactRevealsReceived). Admin-only; the full NID is never returned.
 */
class AdminUserResource extends JsonResource
{
    /** `withCount` aliases for the seven counts this resource returns (BE-9.3). */
    public const COUNT_RELATIONS = [
        'produces as produce_count',
        'equipment as equipment_count',
        'blogs as blog_count',
        'reportsFiled as reports_filed_count',
        'reportsAgainst as reports_against_count',
        'contactRevealsGiven as contact_reveals_given_count',
        'contactRevealsReceived as contact_reveals_received_count',
    ];

    public function toArray(Request $request): array
    {
        return array_merge((new UserPublicResource($this->resource))->toArray($request), [
            'email' => $this->email,
            'phone' => $this->phone,
            'nid_masked' => $this->nidMasked(),
            'has_nid' => $this->hasNid(),
            'role' => $this->role?->value,
            'suspended_at' => $this->suspended_at?->toIso8601String(),
            'last_active_at' => $this->last_active_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'produce_count' => (int) ($this->produce_count ?? 0),
            'equipment_count' => (int) ($this->equipment_count ?? 0),
            'blog_count' => (int) ($this->blog_count ?? 0),
            'reports_filed_count' => (int) ($this->reports_filed_count ?? 0),
            'reports_against_count' => (int) ($this->reports_against_count ?? 0),
            'contact_reveals_given_count' => (int) ($this->contact_reveals_given_count ?? 0),
            'contact_reveals_received_count' => (int) ($this->contact_reveals_received_count ?? 0),
        ]);
    }
}
