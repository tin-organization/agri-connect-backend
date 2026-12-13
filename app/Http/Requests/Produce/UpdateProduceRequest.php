<?php

namespace App\Http\Requests\Produce;

use App\Enums\ProduceCategory;
use App\Enums\ProduceUnit;
use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

/** Listing details only; photos change through POST /produces/{id}/images (UpdateProduceImagesRequest). */
class UpdateProduceRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'title' => 'sometimes|required|string|max:255',
            'description' => 'sometimes|required|string|min:10',
            'category' => ['sometimes', 'required', Rule::in(ProduceCategory::values())],
            'price' => 'sometimes|required|'.$this->priceRule(),
            'unit' => ['sometimes', 'required', Rule::in(ProduceUnit::values())],
            'available_units_left' => 'sometimes|required|integer|min:0|max:999999',
            'location' => 'sometimes|required|string|max:255',
            'harvest_date' => ['sometimes', 'required', 'date', 'before_or_equal:today', 'after_or_equal:'.StoreProduceRequest::oldestHarvestDate()],
        ];
    }

    public function messages(): array
    {
        return (new StoreProduceRequest)->messages();
    }
}
