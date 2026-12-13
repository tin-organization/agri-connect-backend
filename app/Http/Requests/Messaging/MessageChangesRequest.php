<?php

namespace App\Http\Requests\Messaging;

use App\Http\Requests\ApiFormRequest;

/** GET /conversations/{id}/messages/changes?since= (BE-3.5.6). */
class MessageChangesRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'since' => ['required', 'date'],
        ];
    }
}
