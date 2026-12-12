<?php

namespace App\Http\Requests\Equipment;

use App\Enums\EquipmentCategory;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentListingType;
use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

class StoreEquipmentRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'category' => ['required', Rule::in(EquipmentCategory::values())],
            'type' => ['required', Rule::in(EquipmentListingType::values())],
            'condition' => ['required', Rule::in(EquipmentCondition::values())],
            'description' => 'required|string|min:10',
            'price' => 'required|'.$this->priceRule(),
            'location' => 'required|string|max:255',
            'manufacturing_date' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.self::oldestManufacturingDate()],
            ...$this->imageRules(required: true),
        ];
    }

    public function messages(): array
    {
        $maxYears = config('marketplace.equipment.max_age_years');

        return [
            ...$this->imageMessages(),
            'title.required' => 'Equipment title is required',
            'category.in' => 'Category must be one of: '.implode(', ', EquipmentCategory::values()),
            'type.in' => 'Type must be one of: '.implode(', ', EquipmentListingType::values()),
            'condition.in' => 'Condition must be one of: '.implode(', ', EquipmentCondition::values()),
            'description.min' => 'Description must be at least 10 characters',
            'price.min' => 'Price must be at least '.config('marketplace.price.min'),
            'manufacturing_date.before_or_equal' => 'Manufacturing date cannot be in the future',
            'manufacturing_date.after_or_equal' => "Equipment older than {$maxYears} years may not be reliable",
        ];
    }

    public static function oldestManufacturingDate(): string
    {
        return now()->subYears(config('marketplace.equipment.max_age_years'))->toDateString();
    }
}
