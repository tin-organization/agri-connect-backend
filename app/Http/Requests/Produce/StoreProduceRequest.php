<?php

namespace App\Http\Requests\Produce;

use App\Enums\ProduceCategory;
use App\Enums\ProduceUnit;
use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

class StoreProduceRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            ...$this->imageRules(required: true),
            'description' => 'required|string|min:10',
            'category' => ['required', Rule::in(ProduceCategory::values())],
            'price' => 'required|'.$this->priceRule(),
            'unit' => ['required', Rule::in(ProduceUnit::values())],
            'available_units_left' => 'required|integer|min:0|max:999999',
            'location' => 'required|string|max:255',
            'harvest_date' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.self::oldestHarvestDate()],
        ];
    }

    public function messages(): array
    {
        $maxDays = config('marketplace.produce.max_days_since_harvest');

        return [
            ...$this->imageMessages(),
            'title.required' => 'Produce title is required',
            'description.min' => 'Description must be at least 10 characters',
            'category.in' => 'Category must be one of: '.implode(', ', ProduceCategory::values()),
            'unit.in' => 'Unit must be one of: '.implode(', ', ProduceUnit::values()),
            'price.min' => 'Price must be at least '.config('marketplace.price.min'),
            'harvest_date.before_or_equal' => 'Harvest date cannot be in the future',
            'harvest_date.after_or_equal' => "Produce harvested more than {$maxDays} days ago may not be fresh",
        ];
    }

    public static function oldestHarvestDate(): string
    {
        return now()->subDays(config('marketplace.produce.max_days_since_harvest'))->toDateString();
    }
}
