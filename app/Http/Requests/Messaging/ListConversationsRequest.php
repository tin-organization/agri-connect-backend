<?php

namespace App\Http\Requests\Messaging;

use App\Http\Requests\ApiFormRequest;

/** GET /conversations?search=&filter=&per_page=&page= (BE-3.5.3). */
class ListConversationsRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['nullable', 'in:all,buying,selling,archived'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.config('messaging.inbox_max_per_page')],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
