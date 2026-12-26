<?php

namespace App\Http\Requests\Admin;

use App\Enums\AdminActionType;
use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

/** GET /api/admin/actions?action=&admin_id=&per_page=&page= (BE-9.6.1, decision AD6). */
class ListAdminActionsRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'action' => ['nullable', 'string', Rule::in(AdminActionType::values())],
            'admin_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
