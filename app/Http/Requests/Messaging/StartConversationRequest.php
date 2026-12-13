<?php

namespace App\Http\Requests\Messaging;

use App\Rules\Base64String;

/**
 * POST /conversations (BE-3.5.2): the first message of a new chat, with the new
 * conversation key (version 1) locked for both users.
 */
class StartConversationRequest extends MessageContentRequest
{
    public function rules(): array
    {
        return array_merge($this->contentRules(), $this->attachmentRules(), [
            'seller_id' => ['required', 'integer'],
            'key_version' => ['required', 'integer', 'in:1'],
            'keys' => ['required', 'array', 'size:2'],
            'keys.*' => ['array:user_id,wrapped_key,user_key_version'],
            'keys.*.user_id' => ['required', 'integer', 'distinct'],
            'keys.*.wrapped_key' => ['required', 'string', 'max:2000', new Base64String],
            'keys.*.user_key_version' => ['required', 'integer', 'min:1'],
        ]);
    }

    public function messages(): array
    {
        return parent::messages() + [
            'keys.size' => 'Send one key for each of the two people in the chat.',
            'key_version.in' => 'A new chat starts with key version 1.',
        ];
    }
}
