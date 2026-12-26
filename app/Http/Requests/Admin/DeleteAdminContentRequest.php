<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApiFormRequest;

/** DELETE /api/admin/{produces|equipment|blog}/{id} { reason? } (BE-9.4.2, backend plan §3.15, AD4). */
class DeleteAdminContentRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:'.config('admin.reason_max')],
        ];
    }
}
