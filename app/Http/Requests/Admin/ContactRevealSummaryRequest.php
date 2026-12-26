<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApiFormRequest;

/** GET /api/admin/contact-reveals/summary?days=30 (BE-9.5.2). */
class ContactRevealSummaryRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'days' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
