<?php

namespace App\Http\Requests\Messaging;

use App\Http\Requests\ApiFormRequest;

/** DELETE /messages/{id}?for=me|everyone (BE-3.5.8). */
class DeleteMessageRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'for' => ['required', 'in:me,everyone'],
        ];
    }
}
