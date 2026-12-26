<?php

namespace App\Services\Admin;

use App\Enums\AdminActionType;
use App\Models\AdminAction;
use App\Models\User;

/**
 * Writes the append-only admin audit log (BE-9.1, backend plan §3.15, decision AD6).
 * Callers pass the target label as it was at action time so the log survives a deletion.
 */
class AuditLogger
{
    /**
     * @param  array<string, mixed>|null  $meta
     */
    public function record(
        User $admin,
        AdminActionType $action,
        string $targetType,
        int $targetId,
        string $targetLabel,
        ?string $reason = null,
        ?array $meta = null,
    ): AdminAction {
        return AdminAction::create([
            'admin_id' => $admin->id,
            'action' => $action->value,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'target_label' => $targetLabel,
            'reason' => $reason,
            'meta' => $meta,
        ]);
    }
}
