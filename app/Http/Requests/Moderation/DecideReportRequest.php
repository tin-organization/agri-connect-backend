<?php

namespace App\Http\Requests\Moderation;

use App\Enums\ReportDecision;
use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

/** POST /api/admin/reports/{id}/decision (BE-5.6.2, MOD4). */
class DecideReportRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', Rule::in(ReportDecision::values())],
            'note' => ['nullable', 'string', 'max:'.config('moderation.reports.decision_note_max')],
        ];
    }

    public function messages(): array
    {
        return [
            'decision.in' => 'Choose a valid decision.',
        ];
    }
}
