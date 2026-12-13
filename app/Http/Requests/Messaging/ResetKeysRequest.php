<?php

namespace App\Http\Requests\Messaging;

/**
 * POST /messaging/keys/reset (BE-3.3.4): lost PIN. Same data as the setup, plus the
 * account password, so a stolen login token alone can't replace someone's keys.
 */
class ResetKeysRequest extends SetupKeysRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'password' => ['required', 'string'],
        ];
    }
}
