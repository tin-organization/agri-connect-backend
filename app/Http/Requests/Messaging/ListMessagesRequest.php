<?php

namespace App\Http\Requests\Messaging;

use App\Http\Requests\ApiFormRequest;

/**
 * GET /conversations/{id}/messages (BE-3.5.5). At most one of:
 * before (older messages), after (polling for new ones), around (jump to a message).
 */
class ListMessagesRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'before' => ['nullable', 'integer', 'min:1', 'prohibits:after,around'],
            'after' => ['nullable', 'integer', 'min:0', 'prohibits:before,around'],
            'around' => ['nullable', 'integer', 'min:1', 'prohibits:before,after'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.config('messaging.max_page_size')],
        ];
    }
}
