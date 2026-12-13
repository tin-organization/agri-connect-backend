<?php

namespace App\Http\Requests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /{produces|equipment}/{id}/images (BE-2.4, edit mode, owner decision 2026-12-13):
 * sets a listing's photos in one request.
 * - `image_urls[]`: the current photos to keep, in order (must be the listing's own URLs).
 *   Required; send an empty value (`image_urls=`) to keep none.
 * - `images[]`: new files to add after them (optional; same file rules as creating).
 * The result must have between 1 and marketplace.images.max_count photos.
 *
 * One subclass per market says which route parameter holds the listing.
 */
abstract class UpdateListingImagesRequest extends ApiFormRequest
{
    /** The listing from the route (`produce` or `equipment`). */
    abstract public function listing(): Model;

    public function rules(): array
    {
        return [
            'image_urls' => ['present', 'nullable', 'array'],
            'image_urls.*' => ['string', 'distinct', Rule::in($this->listing()->image_urls ?? [])],
            ...$this->imageRules(required: false),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $max = config('marketplace.images.max_count');
                $total = count($this->keptUrls()) + count($this->file('images', []));

                if ($total < 1) {
                    $validator->errors()->add('images', 'A listing needs at least one photo');
                } elseif ($total > $max) {
                    $validator->errors()->add('images', "A listing can have at most {$max} photos");
                }
            },
        ];
    }

    /** @return list<string> */
    public function keptUrls(): array
    {
        return array_values($this->input('image_urls') ?? []);
    }

    public function messages(): array
    {
        return [
            ...$this->imageMessages(),
            'image_urls.present' => 'Send the photos to keep (image_urls)',
            'image_urls.*.in' => 'Only the listing\'s own photos can be kept',
        ];
    }
}
