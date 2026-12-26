<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApiFormRequest;

/** POST /api/admin/users/{id}/suspend { reason? } (BE-9.3.2, backend plan §3.15, AD3). */
class SuspendUserRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:'.config('admin.reason_max')],
        ];
    }
}
