<?php

namespace App\Http\Requests\Messaging;

use App\Http\Requests\ApiFormRequest;
use App\Rules\Base64String;

/** POST /messaging/keys/backup/unlock (BE-3.3.3). */
class UnlockKeyBackupRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'pin_check' => ['required', 'string', 'min:16', 'max:255', new Base64String],
        ];
    }
}
