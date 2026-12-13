<?php

namespace App\Http\Requests\Messaging;

use App\Http\Requests\ApiFormRequest;

/** POST /conversations/{id}/read (BE-3.5.9). */
class MarkReadRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'last_read_message_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
