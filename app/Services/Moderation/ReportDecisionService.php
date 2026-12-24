<?php

namespace App\Services\Moderation;

use App\Enums\ReportDecision;
use App\Enums\ReportStatus;
use App\Enums\ReportTarget;
use App\Exceptions\ModerationException;
use App\Mail\UserWarnedMail;
use App\Models\Blog;
use App\Models\Equipment;
use App\Models\Message;
use App\Models\Produce;
use App\Models\Report;
use App\Models\User;
use App\Services\Messaging\MessageService;
use Carbon\CarbonInterface;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Admin decisions on reports (BE-5.6, backend plan §3.10, decision MOD4).
 * Everything executes immediately:
 * - no_action: close;
 * - warn_user: close + warning email to users.email (decision kept if mail fails, failure logged);
 * - remove_content: close + delete listing/blog (best-effort blog image delete) or wipe a message
 *   for everyone + broadcast MessageDeleted;
 * - suspend_user: close + suspend user + cascade-resolve all other non-resolved reports about
 *   that user with the same action/admin/time and a note referencing this report.
 */
class ReportDecisionService
{
    public function __construct(private readonly MessageService $messages)
    {
    }

    /** @param array{decision: string, note?: string|null} $data */
    public function decide(int $reportId, User $admin, array $data): Report
    {
        $decision = ReportDecision::from($data['decision']);
        $note = $data['note'] ?? null;

        $report = Report::query()->find($reportId);
        if (! $report) {
            throw $this->notFound();
        }
        if ($report->status === ReportStatus::RESOLVED) {
            throw $this->alreadyResolved();
        }

        // Message wipe runs before the decision row is written: if it fails, the report stays open.
        if ($decision === ReportDecision::REMOVE_CONTENT && $report->reportable_type === ReportTarget::MESSAGE->value) {
            $message = Message::query()->find($report->reportable_id);
            if ($message) {
                $this->messages->removeContent($message);
            }
        }

        $decidedAt = now();
        $cloudinaryPublicId = null;

        $report = DB::transaction(function () use ($reportId, $admin, $decision, $note, $decidedAt, &$cloudinaryPublicId) {
            $fresh = Report::query()->lockForUpdate()->find($reportId);
            if (! $fresh) {
                throw $this->notFound();
            }
            if ($fresh->status === ReportStatus::RESOLVED) {
                throw $this->alreadyResolved();
            }

            if ($decision === ReportDecision::REMOVE_CONTENT && $fresh->reportable_type !== ReportTarget::MESSAGE->value) {
                $cloudinaryPublicId = $this->deleteListingOrBlog($fresh);
            }

            if ($decision === ReportDecision::SUSPEND_USER) {
                $this->suspendReportedUser($fresh, $admin, $decidedAt, $note);
            }

            $fresh->forceFill([
                'status' => ReportStatus::RESOLVED->value,
                'decision' => $decision->value,
                'decision_note' => $note,
                'decided_by' => $admin->id,
                'decided_at' => $decidedAt,
            ])->save();

            return $fresh;
        });

        if ($cloudinaryPublicId !== null) {
            try {
                Cloudinary::destroy($cloudinaryPublicId);
            } catch (Throwable $e) {
                Log::warning('Could not delete a removed blog image from Cloudinary', [
                    'report_id' => $report->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($decision === ReportDecision::WARN_USER) {
            $this->emailWarning($report, $note);
        }

        return $report->fresh();
    }

    /** Deletes the reported listing/blog row. Returns the blog image public id to remove after commit. */
    private function deleteListingOrBlog(Report $report): ?string
    {
        if ($report->reportable_type === ReportTarget::PRODUCE->value) {
            Produce::query()->find($report->reportable_id)?->delete();

            return null;
        }

        if ($report->reportable_type === ReportTarget::EQUIPMENT->value) {
            Equipment::query()->find($report->reportable_id)?->delete();

            return null;
        }

        if ($report->reportable_type === ReportTarget::BLOG->value) {
            $blog = Blog::query()->find($report->reportable_id);

            if (! $blog) {
                return null;
            }

            $publicId = $blog->public_id;
            $blog->delete();

            return $publicId;
        }

        return null;
    }

    private function suspendReportedUser(Report $report, User $admin, CarbonInterface $decidedAt, ?string $note): void
    {
        $userId = $report->reported_user_id;

        if (! $userId) {
            return;
        }

        User::query()->whereKey($userId)->update(['suspended_at' => $decidedAt]);

        $cascadeNote = 'Suspended due to report #'.$report->id
            .($note !== null && $note !== '' ? ': '.$note : '');

        Report::query()
            ->where('reported_user_id', $userId)
            ->where('id', '!=', $report->id)
            ->where('status', '!=', ReportStatus::RESOLVED->value)
            ->update([
                'status' => ReportStatus::RESOLVED->value,
                'decision' => ReportDecision::SUSPEND_USER->value,
                'decision_note' => $cascadeNote,
                'decided_by' => $admin->id,
                'decided_at' => $decidedAt,
                'updated_at' => now(),
            ]);
    }

    private function emailWarning(Report $report, ?string $note): void
    {
        $user = User::query()->find($report->reported_user_id);

        if (! $user || ! $user->email) {
            return;
        }

        try {
            Mail::to($user->email)->send(new UserWarnedMail($user->name, $note));
        } catch (Throwable $e) {
            Log::warning('Could not send the warning email.', [
                'report_id' => $report->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function notFound(): ModerationException
    {
        return new ModerationException('Report not found.', 404, 'REPORT_NOT_FOUND');
    }

    private function alreadyResolved(): ModerationException
    {
        return new ModerationException('This report is already resolved.', 409, 'REPORT_RESOLVED');
    }
}
