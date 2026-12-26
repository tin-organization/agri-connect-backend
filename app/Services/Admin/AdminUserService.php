<?php

namespace App\Services\Admin;

use App\Enums\AdminActionType;
use App\Enums\ReportDecision;
use App\Enums\ReportStatus;
use App\Exceptions\ModerationException;
use App\Http\Resources\AdminUserResource;
use App\Models\AdminAction;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Admin user detail + direct suspend/unsuspend (BE-9.3, backend plan §3.15, decision AD3).
 *
 * Suspend sets `suspended_at` and, in the same transaction, resolves every non-resolved report
 * about the user (`suspend_user`, note "Suspended manually by admin" + optional reason) and
 * every non-resolved report the user filed (`no_action`, note "Reporter suspended by admin" +
 * optional reason), then writes one `admin_actions` audit row. Queued pending_ai jobs become
 * stale automatically: ReviewReportJob ignores reports that are no longer pending_ai.
 * Unsuspend clears `suspended_at`, never reopens reports, and audits `user_unsuspended`.
 */
class AdminUserService
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /** Find one user with the admin fields' relations/counts, or 404 USER_NOT_FOUND. */
    public function find(int $id): User
    {
        $user = User::query()
            ->with('avatar')
            ->withCount(AdminUserResource::COUNT_RELATIONS)
            ->find($id);

        if (! $user) {
            throw $this->notFound();
        }

        return $user;
    }

    /**
     * @return array{user: User, cascade: array{reports_about_resolved: int, reports_filed_resolved: int}}
     */
    public function suspend(int $id, User $admin, ?string $reason = null): array
    {
        $reason = $this->normalizeReason($reason);

        $cascade = DB::transaction(function () use ($id, $admin, $reason) {
            $user = User::query()->lockForUpdate()->find($id);

            if (! $user) {
                throw $this->notFound();
            }
            if ($user->id === $admin->id) {
                throw new ModerationException("You can't suspend your own account.", 422, 'CANNOT_SUSPEND_SELF');
            }
            if ($user->isSuspended()) {
                throw new ModerationException('This user is already suspended.', 409, 'ALREADY_SUSPENDED');
            }

            $now = now();

            User::query()->whereKey($user->id)->update(['suspended_at' => $now]);

            // Reports about the user (the user is the reported user).
            $aboutResolved = Report::query()
                ->where('reported_user_id', $user->id)
                ->where('status', '!=', ReportStatus::RESOLVED->value)
                ->update([
                    'status' => ReportStatus::RESOLVED->value,
                    'decision' => ReportDecision::SUSPEND_USER->value,
                    'decision_note' => 'Suspended manually by admin'.$this->reasonSuffix($reason),
                    'decided_by' => $admin->id,
                    'decided_at' => $now,
                    'updated_at' => $now,
                ]);

            // Reports the user filed (still non-resolved after the update above).
            $filedResolved = Report::query()
                ->where('reporter_id', $user->id)
                ->where('status', '!=', ReportStatus::RESOLVED->value)
                ->update([
                    'status' => ReportStatus::RESOLVED->value,
                    'decision' => ReportDecision::NO_ACTION->value,
                    'decision_note' => 'Reporter suspended by admin'.$this->reasonSuffix($reason),
                    'decided_by' => $admin->id,
                    'decided_at' => $now,
                    'updated_at' => $now,
                ]);

            $counts = [
                'reports_about_resolved' => $aboutResolved,
                'reports_filed_resolved' => $filedResolved,
            ];

            $this->audit->record(
                $admin,
                AdminActionType::USER_SUSPENDED,
                AdminAction::TARGET_USER,
                $user->id,
                $user->name,
                $reason,
                $counts,
            );

            return $counts;
        });

        return [
            'user' => $this->find($id),
            'cascade' => $cascade,
        ];
    }

    /** Clear `suspended_at`; resolved reports stay as they are and nothing is reopened. */
    public function unsuspend(int $id, User $admin): User
    {
        DB::transaction(function () use ($id, $admin) {
            $user = User::query()->lockForUpdate()->find($id);

            if (! $user) {
                throw $this->notFound();
            }
            if (! $user->isSuspended()) {
                throw new ModerationException('This user is not suspended.', 409, 'NOT_SUSPENDED');
            }

            User::query()->whereKey($user->id)->update(['suspended_at' => null]);

            $this->audit->record(
                $admin,
                AdminActionType::USER_UNSUSPENDED,
                AdminAction::TARGET_USER,
                $user->id,
                $user->name,
            );
        });

        return $this->find($id);
    }

    private function normalizeReason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $reason = trim($reason);

        return $reason === '' ? null : $reason;
    }

    private function reasonSuffix(?string $reason): string
    {
        return $reason === null ? '' : ': '.$reason;
    }

    private function notFound(): ModerationException
    {
        return new ModerationException('User not found.', 404, 'USER_NOT_FOUND');
    }
}
