<?php

namespace App\Http\Requests\Moderation;

use App\Enums\ReportReason;
use App\Enums\ReportTarget;
use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /reports (BE-5.4, plan §3.10, decision MOD1): report a message, listing or blog post.
 * `message_text` is the reporter browser's decrypted text for message reports (empty for
 * attachment-only messages); the server can't read messages itself.
 */
class StoreReportRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'reportable_type' => ['required', 'string', Rule::in(ReportTarget::values())],
            'reportable_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', Rule::in(ReportReason::values())],
            'details' => ['nullable', 'string', 'max:'.config('moderation.reports.details_max')],
            'message_text' => ['nullable', 'string', 'max:'.config('moderation.reports.message_text_max')],
        ];
    }

    public function messages(): array
    {
        return [
            'reportable_type.in' => 'That type of content cannot be reported.',
            'reason.in' => 'Choose a valid reason.',
        ];
    }
}
