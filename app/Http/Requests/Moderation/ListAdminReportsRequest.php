<?php

namespace App\Http\Requests\Moderation;

use App\Enums\AiVerdict;
use App\Enums\ReportStatus;
use App\Enums\ReportTarget;
use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

/** GET /api/admin/reports?status=&type=&verdict=&per_page=&page= (BE-5.6.1). */
class ListAdminReportsRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', Rule::in(ReportStatus::values())],
            'type' => ['nullable', 'string', Rule::in(ReportTarget::values())],
            'verdict' => ['nullable', 'string', Rule::in(AiVerdict::values())],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
