<?php

namespace App\Http\Requests\Messaging;

use App\Http\Requests\ApiFormRequest;
use App\Rules\Base64String;
use App\Support\ListingTypes;

/**
 * The encrypted content shared by sending, starting a chat and editing (plan §3.5).
 * The text inside is checked in the browser (length; "a card needs text", R1): the server
 * only sees ciphertext. Files arrive encrypted: only their number and size can be checked.
 */
abstract class MessageContentRequest extends ApiFormRequest
{
    protected function contentRules(): array
    {
        return [
            'ciphertext' => ['required', 'string', 'max:'.config('messaging.max_ciphertext_chars'), new Base64String],
            'iv' => ['required', 'string', 'max:64', new Base64String],
            'key_version' => ['required', 'integer', 'min:1'],
        ];
    }

    protected function attachmentRules(): array
    {
        $attachments = config('messaging.attachments');
        $maxKb = $attachments['max_kb'] + (int) ceil($attachments['overhead_bytes'] / 1024);

        return [
            'files' => ['sometimes', 'array', 'max:'.$attachments['max_files']],
            'files.*' => ['file', 'max:'.$maxKb],
            'listing_type' => ['nullable', 'required_with:listing_id', 'in:'.implode(',', ListingTypes::names())],
            'listing_id' => ['nullable', 'required_with:listing_type', 'integer'],
            'reply_to_message_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        $attachments = config('messaging.attachments');

        return [
            'files.max' => 'You can send at most '.$attachments['max_files'].' files in one message.',
            'files.*.max' => 'Each file must be no larger than '.($attachments['max_kb'] / 1024).' MB.',
        ];
    }
}
