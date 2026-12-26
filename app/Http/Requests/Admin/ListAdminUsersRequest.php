<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

/** GET /api/admin/users?search=&role=&suspended=&per_page=&page= (BE-9.3.1). */
class ListAdminUsersRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string'],
            'role' => ['nullable', 'string', Rule::in(UserRole::values())],
            'suspended' => ['nullable', Rule::in(['0', '1'])],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'suspended.in' => 'The suspended filter must be 1 (suspended) or 0 (active).',
        ];
    }
}
