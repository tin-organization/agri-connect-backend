<?php

namespace App\Http\Middleware\Produce_Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ProduceValidationMiddleware
{
    /**
     * Handle an incoming request.
     * Validates produce data before creation or update.
     */
    public function handle(Request $request, Closure $next)
    {
        // Define validation rules
        $rules = [
            'title' => 'required|string|max:255',
            'images' => 'required|array|min:1|max:5',            // <-- files
            'images.*' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:5120', // max 5MB per image
            'description' => 'required|string|min:10',
            'category' => 'required|string|in:fruits,vegetables,grains,herbs,dairy,meat',
            'price' => 'required|numeric|min:0.01|max:999999.99',
            'unit' => 'required|string|in:kg,grams,pieces,bunches,liters',
            'available_units_left' => 'required|integer|min:0|max:999999',
            'location' => 'required|string|max:255',
            'harvest_date' => 'required|date|before_or_equal:today',
        ];

        // Custom messages
        $messages = [
            'title.required' => 'Produce title is required',
            'images.required' => 'At least one image is required',
            'images.*.image' => 'Each uploaded file must be a valid image',
            'images.*.mimes' => 'Images must be jpeg, png, jpg, gif, or webp',
            'images.*.max' => 'Each image must be no larger than 5MB',
            'description.min' => 'Description must be at least 10 characters',
            'category.in' => 'Category must be one of: fruits, vegetables, grains, herbs, dairy, meat',
            'price.min' => 'Price must be at least 0.01',
            'harvest_date.before_or_equal' => 'Harvest date cannot be in the future',
            'unit.in' => 'Unit must be one of: kg, grams, pieces, bunches, liters',
        ];

        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        // Additional business logic: warn if produce is older than 30 days
        $harvestDate = Carbon::parse($request->harvest_date);
        $daysSinceHarvest = $harvestDate->diffInDays(Carbon::now());

        if ($daysSinceHarvest > 30) {
            return response()->json([
                'error' => 'Produce harvested more than 30 days ago may not be fresh',
                'harvest_date' => $request->harvest_date,
                'days_since_harvest' => $daysSinceHarvest
            ], 400);
        }

        return $next($request);
    }
}
