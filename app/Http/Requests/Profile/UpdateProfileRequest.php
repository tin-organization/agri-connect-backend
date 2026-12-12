<?php

namespace App\Http\Requests\Profile;

use App\Http\Requests\ApiFormRequest;
use App\Models\User;
use App\Support\Nid;
use Closure;

/**
 * PUT /profile/update. For now: location and NID (BE-1.2). BE-1.6 adds phone, address, privacy.
 *
 * NID rules (backend plan §1.5, decision Q3):
 * - Once a user has an NID it can't be changed. An incoming `nid` is ignored for now, because the
 *   current profile page sends the field back on every save; BE-1.6 turns this into a 422.
 * - Digits only after normalising, 10, 13 or 17 long, unique (checked by `nid_hash`).
 */
class UpdateProfileRequest extends ApiFormRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->has('nid')) {
            return;
        }

        if ($this->user()->hasNid() || ! filled($this->input('nid'))) {
            $this->getInputSource()->remove('nid');

            return;
        }

        $this->merge(['nid' => Nid::normalize($this->input('nid'))]);
    }

    public function rules(): array
    {
        $lengths = config('profile.nid.lengths');

        return [
            'location' => 'nullable|string|max:500',
            'nid' => [
                'sometimes',
                'string',
                function (string $attribute, mixed $value, Closure $fail) use ($lengths) {
                    if (! Nid::isValid($value)) {
                        $fail('NID must be '.implode(', ', array_slice($lengths, 0, -1)).' or '.end($lengths).' digits');

                        return;
                    }

                    $taken = User::query()
                        ->whereKeyNot($this->user()->id)
                        ->where('nid_hash', Nid::hash($value))
                        ->exists();

                    if ($taken) {
                        $fail('This NID is already registered to another account');
                    }
                },
            ],
        ];
    }
}
