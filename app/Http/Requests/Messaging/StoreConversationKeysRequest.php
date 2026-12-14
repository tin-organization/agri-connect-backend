<?php

namespace App\Http\Requests\Messaging;

use App\Http\Requests\ApiFormRequest;
use App\Rules\Base64String;

/**
 * POST /conversations/{id}/keys (BE-3.3.6): a new conversation key version, locked
 * for both participants, after one of them reset their keys.
 */
class StoreConversationKeysRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'keys' => ['required', 'array', 'size:2'],
            'keys.*' => ['array:user_id,wrapped_key,user_key_version'],
            'keys.*.user_id' => ['required', 'integer', 'distinct'],
            'keys.*.wrapped_key' => ['required', 'string', 'max:2000', new Base64String],
            'keys.*.user_key_version' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'keys.size' => 'Send one key for each of the two people in the chat.',
        ];
    }
}
