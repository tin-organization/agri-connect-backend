<?php

namespace App\Http\Middleware;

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
        // Define validation rules based on Produce model
        $rules = [
            'title' => 'required|string|max:255',
            'image_urls' => 'required|array|min:1',
            'image_urls.*' => 'url',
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
            'image_urls.required' => 'At least one image URL is required',
            'image_urls.*.url' => 'Each image URL must be valid',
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

        // Additional business logic validation
        $harvestDate = Carbon::parse($request->harvest_date);
        $daysSinceHarvest = $harvestDate->diffInDays(Carbon::now());

        // Warn if produce is very old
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