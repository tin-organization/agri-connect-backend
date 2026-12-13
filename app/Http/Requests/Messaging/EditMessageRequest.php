<?php

namespace App\Http\Requests\Messaging;

/** PATCH /messages/{id} (BE-3.5.8): the new encrypted text. */
class EditMessageRequest extends MessageContentRequest
{
    public function rules(): array
    {
        return $this->contentRules();
    }
}
