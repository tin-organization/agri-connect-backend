<?php

namespace App\Http\Requests\Profile;

use App\Http\Requests\ApiFormRequest;

/** POST /profile/avatar (multipart, field `avatar`). Limits in config/profile.php → avatar. */
class UpdateAvatarRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $avatar = config('profile.avatar');

        return [
            // `mimes` checks the real file content, not just the extension
            'avatar' => ['required', 'file', 'image', 'mimes:'.implode(',', $avatar['mimes']), 'max:'.$avatar['max_kb']],
        ];
    }

    public function messages(): array
    {
        $avatar = config('profile.avatar');

        return [
            'avatar.required' => 'Please choose an image',
            'avatar.image' => 'The avatar must be an image',
            'avatar.mimes' => 'The avatar must be one of: '.implode(', ', $avatar['mimes']),
            'avatar.max' => 'The avatar must be no larger than '.($avatar['max_kb'] / 1024).' MB',
        ];
    }
}
