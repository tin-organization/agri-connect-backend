<?php

namespace App\Services\Moderation;

use App\Enums\MessageType;
use App\Enums\ReportStatus;
use App\Enums\ReportTarget;
use App\Exceptions\ModerationException;
use App\Jobs\ReviewReportJob;
use App\Models\Blog;
use App\Models\ConversationParticipant;
use App\Models\Equipment;
use App\Models\Message;
use App\Models\Produce;
use App\Models\Report;
use App\Models\User;

/**
 * Report submission (BE-5.4, backend plan §3.10, decisions MOD1/MOD2):
 * - one polymorphic `reports` row with a content snapshot taken now (listings/blog from the
 *   server; messages from the reporter browser's decrypted `message_text`, since messages are
 *   end-to-end encrypted, E1);
 * - no self-reports; one open report per reporter + target (409 ALREADY_REPORTED);
 * - a successful AI report for the same target + snapshot_hash is reused (status ai_reviewed,
 *   no new job); otherwise the report starts pending_ai and ReviewReportJob is dispatched after
 *   the row is committed (no surrounding transaction).
 */
class ReportService
{
    public function submit(User $reporter, array $data): Report
    {
        $target = ReportTarget::from($data['reportable_type']);
        $targetId = (int) $data['reportable_id'];
        $messageText = (string) ($data['message_text'] ?? '');

        [$reportedUserId, $snapshot] = match ($target) {
            ReportTarget::PRODUCE => $this->produceTarget(Produce::query()->find($targetId), $reporter),
            ReportTarget::EQUIPMENT => $this->equipmentTarget(Equipment::query()->find($targetId), $reporter),
            ReportTarget::BLOG => $this->blogTarget(Blog::query()->find($targetId), $reporter),
            ReportTarget::MESSAGE => $this->messageTarget(Message::query()->find($targetId), $reporter, $messageText),
        };

        $type = $target->value;

        $alreadyOpen = Report::query()
            ->where('reporter_id', $reporter->id)
            ->where('reportable_type', $type)
            ->where('reportable_id', $targetId)
            ->where('status', '!=', ReportStatus::RESOLVED->value)
            ->exists();

        if ($alreadyOpen) {
            throw new ModerationException('You have already reported this. It is still being reviewed.', 409, 'ALREADY_REPORTED');
        }

        $snapshotHash = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // Dedupe AI cost (MOD2): reuse a successful AI report for the same content.
        $reusable = Report::query()
            ->where('reportable_type', $type)
            ->where('reportable_id', $targetId)
            ->where('snapshot_hash', $snapshotHash)
            ->whereNotNull('ai_report')
            ->whereIn('status', [ReportStatus::AI_REVIEWED->value, ReportStatus::RESOLVED->value])
            ->orderByDesc('id')
            ->first();

        $report = Report::create([
            'reporter_id' => $reporter->id,
            'reportable_type' => $type,
            'reportable_id' => $targetId,
            'reported_user_id' => $reportedUserId,
            'reason' => $data['reason'],
            'details' => $data['details'] ?? null,
            'snapshot' => $snapshot,
            'snapshot_hash' => $snapshotHash,
            'status' => $reusable ? ReportStatus::AI_REVIEWED->value : ReportStatus::PENDING_AI->value,
            'ai_report' => $reusable?->ai_report,
            'ai_model' => $reusable?->ai_model,
            'ai_checked_at' => $reusable ? now() : null,
        ]);

        // No transaction wraps the insert, so the row is committed before the job is queued.
        if (! $reusable) {
            ReviewReportJob::dispatch($report->id);
        }

        return $report;
    }

    /**
     * Admin retry of the AI check (BE-5.5/BE-5.6.4, MOD2): only from `ai_failed` or `ai_reviewed`.
     * Clears old AI fields, sets `pending_ai` and dispatches a fresh job. 409 when already
     * pending or resolved.
     */
    public function recheck(Report $report): Report
    {
        if ($report->status === ReportStatus::RESOLVED) {
            throw new ModerationException("A resolved report can't be checked again.", 409, 'REPORT_RESOLVED');
        }

        if ($report->status === ReportStatus::PENDING_AI) {
            throw new ModerationException('The AI check is already pending.', 409, 'REPORT_PENDING');
        }

        $report->forceFill([
            'status' => ReportStatus::PENDING_AI->value,
            'ai_report' => null,
            'ai_model' => null,
            'ai_checked_at' => null,
        ])->save();

        ReviewReportJob::dispatch($report->id);

        return $report;
    }

    /** @return array{0: int, 1: array<string, mixed>} [reported user id, snapshot] */
    private function produceTarget(?Produce $listing, User $reporter): array
    {
        if (! $listing) {
            throw $this->targetNotFound();
        }

        $this->assertNotOwn((int) $listing->user_id, $reporter);

        return [(int) $listing->user_id, [
            'listing_kind' => 'produce',
            'title' => $listing->title,
            'description' => $listing->description,
            'category' => $listing->category,
            'price' => (string) $listing->price,
            'unit' => $listing->unit,
            'available_units_left' => (int) $listing->available_units_left,
            'location' => $listing->location,
            'harvest_date' => $listing->harvest_date?->toDateString(),
            'image_urls' => array_values($listing->image_urls ?? []),
        ]];
    }

    /** @return array{0: int, 1: array<string, mixed>} [reported user id, snapshot] */
    private function equipmentTarget(?Equipment $listing, User $reporter): array
    {
        if (! $listing) {
            throw $this->targetNotFound();
        }

        $this->assertNotOwn((int) $listing->user_id, $reporter);

        return [(int) $listing->user_id, [
            'listing_kind' => 'equipment',
            'title' => $listing->title,
            'description' => $listing->description,
            'category' => $listing->category,
            'equipment_type' => $listing->type,
            'condition' => $listing->condition,
            'price' => (string) $listing->price,
            'location' => $listing->location,
            'manufacturing_date' => $listing->manufacturing_date?->toDateString(),
            'image_urls' => array_values($listing->image_urls ?? []),
        ]];
    }

    /** @return array{0: int, 1: array<string, mixed>} [reported user id, snapshot] */
    private function blogTarget(?Blog $blog, User $reporter): array
    {
        if (! $blog) {
            throw $this->targetNotFound();
        }

        $this->assertNotOwn((int) $blog->user_id, $reporter);

        return [(int) $blog->user_id, [
            'title' => $blog->title,
            'description' => $blog->description,
            'category' => $blog->category,
            'image_url' => $blog->image_url,
            'blogger_name' => $blog->blogger_name,
        ]];
    }

    /** @return array{0: int, 1: array<string, mixed>} [reported user id, snapshot] */
    private function messageTarget(?Message $message, User $reporter, string $messageText): array
    {
        if (! $message) {
            throw $this->targetNotFound();
        }

        $conversation = $message->conversation()->first();
        $participant = $conversation && $conversation->hasParticipant($reporter)
            ? ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $reporter->id)
                ->first()
            : null;

        if (! $participant) {
            throw new ModerationException('You are not part of this conversation.', 403, 'FORBIDDEN');
        }

        $notVisible = $message->type === MessageType::SYSTEM
            || $message->isDeletedForEveryone()
            || (int) $message->id <= (int) $participant->cleared_up_to_message_id
            || $message->hiddenFor()->whereKey($reporter->id)->exists();

        if ($notVisible) {
            throw new ModerationException("This message can't be reported.", 422, 'NOT_REPORTABLE');
        }

        if ((int) $message->sender_id === $reporter->id) {
            throw new ModerationException("You can't report your own content.", 422, 'CANNOT_REPORT_OWN');
        }

        $attachmentCount = $message->type === MessageType::ATTACHMENT
            ? $message->attachments()->count()
            : 0;

        return [(int) $message->sender_id, [
            'conversation_id' => (int) $message->conversation_id,
            'message_id' => (int) $message->id,
            'sender_id' => (int) $message->sender_id,
            'message_type' => $message->type->value,
            'message_text' => $messageText,
            'attachment_count' => $attachmentCount,
        ]];
    }

    private function assertNotOwn(int $ownerId, User $reporter): void
    {
        if ($ownerId === $reporter->id) {
            throw new ModerationException("You can't report your own content.", 422, 'CANNOT_REPORT_OWN');
        }
    }

    private function targetNotFound(): ModerationException
    {
        return new ModerationException('The content you are trying to report was not found.', 404, 'TARGET_NOT_FOUND');
    }
}
