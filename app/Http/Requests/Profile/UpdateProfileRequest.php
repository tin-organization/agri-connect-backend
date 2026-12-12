<?php

namespace App\Http\Requests\Profile;

use App\Http\Requests\ApiFormRequest;
use App\Models\User;
use App\Rules\ValidLocation;
use App\Support\Nid;
use App\Support\Phone;
use Closure;
use Illuminate\Validation\Rule;

/**
 * PUT /profile (and the old PUT /profile/update). Backend plan §1.5, BE-1.6.1.
 *
 * Partial update: only the fields sent are changed. Sending a field as null (or "") clears it,
 * except the NID, which can't be changed or removed once set (decision Q3).
 *
 * - phone: Bangladeshi mobile, normalised to +8801XXXXXXXXX, unique.
 * - nid: 10, 13 or 17 digits, unique by hash; rejected when the user already has one.
 * - division, district, upazila: a group checked with ValidLocation. If any of them is sent,
 *   division and district are required, and upazila is set to what was sent (or cleared),
 *   so an old upazila can't end up in a new district.
 * - address_line, show_phone_on_listings.
 * - location: old free-text field, kept until the frontend uses the address fields (BE-1.6.6).
 */
class UpdateProfileRequest extends ApiFormRequest
{
    public const ADDRESS_FIELDS = ['division', 'district', 'upazila'];

    protected function prepareForValidation(): void
    {
        $input = [];

        // "" means "clear" for the optional text fields
        foreach (['phone', 'division', 'district', 'upazila', 'address_line', 'location'] as $field) {
            if ($this->has($field) && is_string($this->input($field)) && trim($this->input($field)) === '') {
                $input[$field] = null;
            }
        }

        if ($this->filled('phone')) {
            $input['phone'] = Phone::normalize($this->input('phone'));
        }

        if ($this->has('nid')) {
            if (! filled($this->input('nid'))) {
                $this->getInputSource()->remove('nid');
            } else {
                $input['nid'] = Nid::normalize($this->input('nid'));
            }
        }

        // The address is one group: sending any part of it sets the whole of it.
        // Missing parts become null, so "division required" fires and an old upazila is cleared.
        if ($this->hasAny(self::ADDRESS_FIELDS)) {
            foreach (self::ADDRESS_FIELDS as $field) {
                if (! $this->has($field)) {
                    $input[$field] = null;
                }
            }
        }

        $this->merge($input);
    }

    public function rules(): array
    {
        $user = $this->user();
        $lengths = config('profile.nid.lengths');

        return [
            'phone' => ['sometimes', 'nullable', 'string', 'regex:'.Phone::PATTERN, Rule::unique('users', 'phone')->ignore($user->id)],

            'nid' => [
                'sometimes',
                'string',
                function (string $attribute, mixed $value, Closure $fail) use ($user, $lengths) {
                    if ($user->hasNid()) {
                        $fail("Your NID can't be changed once it's saved");

                        return;
                    }

                    if (! Nid::isValid($value)) {
                        $fail('NID must be '.implode(', ', array_slice($lengths, 0, -1)).' or '.end($lengths).' digits');

                        return;
                    }

                    $taken = User::query()
                        ->whereKeyNot($user->id)
                        ->where('nid_hash', Nid::hash($value))
                        ->exists();

                    if ($taken) {
                        $fail('This NID is already registered to another account');
                    }
                },
            ],

            'division' => ['sometimes', 'nullable', 'string', 'required_with:district,upazila', new ValidLocation('division')],
            'district' => ['sometimes', 'nullable', 'string', 'required_with:division,upazila', new ValidLocation('district')],
            'upazila' => ['sometimes', 'nullable', 'string', new ValidLocation('upazila')],
            'address_line' => ['sometimes', 'nullable', 'string', 'max:255'],

            'show_phone_on_listings' => ['sometimes', 'boolean'],

            'location' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a Bangladeshi mobile number, e.g. 01712345678',
            'phone.unique' => 'This phone number is already used by another account',
            'division.required_with' => 'Please choose a division',
            'district.required_with' => 'Please choose a district',
            'address_line.max' => 'The address line can be at most 255 characters',
            'show_phone_on_listings.boolean' => 'Show phone on listings must be on or off',
        ];
    }
}
