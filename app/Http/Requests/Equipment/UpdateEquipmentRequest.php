<?php

namespace App\Http\Requests\Equipment;

use App\Enums\EquipmentCategory;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentListingType;
use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

/**
 * Listing details only; photos change through POST /equipment/{id}/images
 * (UpdateEquipmentImagesRequest, BE-2.4.4), so `images` / `image_urls` are ignored here.
 * Uses the same values as creation. (It previously expected different ones,
 * e.g. "Tractor" / "Tillage Equipment", so updates with valid data failed.)
 */
class UpdateEquipmentRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'title' => 'sometimes|required|string|max:255',
            'category' => ['sometimes', 'required', Rule::in(EquipmentCategory::values())],
            'type' => ['sometimes', 'required', Rule::in(EquipmentListingType::values())],
            'condition' => ['sometimes', 'required', Rule::in(EquipmentCondition::values())],
            'description' => 'sometimes|required|string|min:10',
            'price' => 'sometimes|required|'.$this->priceRule(),
            'location' => 'sometimes|required|string|max:255',
            'manufacturing_date' => ['sometimes', 'required', 'date', 'before_or_equal:today', 'after_or_equal:'.StoreEquipmentRequest::oldestManufacturingDate()],
        ];
    }

    public function messages(): array
    {
        return (new StoreEquipmentRequest)->messages();
    }
}
