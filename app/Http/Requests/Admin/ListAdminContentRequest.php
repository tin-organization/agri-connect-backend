<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

/**
 * Shared query validation for the admin content lists (BE-9.4.2): search, category (each
 * module supplies its own allowed values), per_page and page. Newest first is fixed.
 */
abstract class ListAdminContentRequest extends ApiFormRequest
{
    /** @return list<string> */
    abstract protected function categories(): array;

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string'],
            'category' => ['nullable', 'string', Rule::in($this->categories())],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
