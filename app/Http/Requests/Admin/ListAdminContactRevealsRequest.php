<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApiFormRequest;
use App\Support\ListingTypes;
use Illuminate\Validation\Rule;

/** GET /api/admin/contact-reveals?viewer_id=&seller_id=&type=&from=&to=&per_page=&page= (BE-9.5.2). */
class ListAdminContactRevealsRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'viewer_id' => ['nullable', 'integer', 'min:1'],
            'seller_id' => ['nullable', 'integer', 'min:1'],
            'type' => ['nullable', 'string', Rule::in(ListingTypes::names())],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
