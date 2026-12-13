<?php

namespace App\Http\Requests\Messaging;

/** POST /conversations/{id}/messages (BE-3.5.7). Multipart when files are attached. */
class SendMessageRequest extends MessageContentRequest
{
    public function rules(): array
    {
        return $this->contentRules() + $this->attachmentRules();
    }
}
