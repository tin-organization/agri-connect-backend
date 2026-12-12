<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Base request for JSON API endpoints.
 *
 * Validation failures return 422 with:
 *   { success: false, error: "<first message>", message: "<first message>", errors: {...} }
 * Both `error` and `message` hold the first readable message, because different
 * frontend screens show one or the other.
 */
abstract class ApiFormRequest extends FormRequest
{
    /** Authentication and ownership are handled by route middleware and controllers. */
    public function authorize(): bool
    {
        return true;
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'error' => $validator->errors()->first(),
            'message' => $validator->errors()->first(),
            'errors' => $validator->errors(),
        ], 422));
    }

    /** Shared image rules from config/marketplace.php. */
    protected function imageRules(bool $required): array
    {
        $images = config('marketplace.images');

        return [
            'images' => [$required ? 'required' : 'sometimes', 'array', 'min:1', 'max:'.$images['max_count']],
            'images.*' => ['image', 'mimes:'.implode(',', $images['mimes']), 'max:'.$images['max_kb']],
        ];
    }

    protected function imageMessages(): array
    {
        $images = config('marketplace.images');

        return [
            'images.required' => 'At least one image is required',
            'images.max' => 'You can upload at most '.$images['max_count'].' images',
            'images.*.image' => 'Each uploaded file must be a valid image',
            'images.*.mimes' => 'Images must be one of: '.implode(', ', $images['mimes']),
            'images.*.max' => 'Each image must be no larger than '.($images['max_kb'] / 1024).' MB',
        ];
    }

    protected function priceRule(): string
    {
        return 'numeric|min:'.config('marketplace.price.min').'|max:'.config('marketplace.price.max');
    }
}
