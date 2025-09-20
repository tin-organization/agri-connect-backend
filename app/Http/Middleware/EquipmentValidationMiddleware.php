<?php

namespace App\Http\Middleware\Equipment_Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class EquipmentValidationMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        // Validation rules
        $rules = [
            'title' => 'required|string|max:255',
            'category' => 'required|string|in:tractor,harvester,tillage,seeding,irrigation',
            'type' => 'required|string|in:for rent,for sale',
            'condition' => 'required|string|in:new,like new,used,for parts',
            'description' => 'required|string|min:10',
            'price' => 'required|numeric|min:0.01|max:999999.99',
            'location' => 'required|string|max:255',
            'manufacturing_date' => 'required|date|before_or_equal:today',
        ];

        // Custom messages
        $messages = [
            'title.required' => 'Equipment title is required',
            'category.in' => 'Category must be one of: tractor, harvester, tillage, seeding, irrigation',
            'type.in' => 'Type must be either: for rent or for sale',
            'condition.in' => 'Condition must be one of: new, like new, used, for parts',
            'description.min' => 'Description must be at least 10 characters',
            'price.min' => 'Price must be at least 0.01',
            'manufacturing_date.before_or_equal' => 'Manufacturing date cannot be in the future',
        ];

        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        // Extra business rule: reject if equipment is older than 20 years
        $manufacturingDate = Carbon::parse($request->manufacturing_date);
        $yearsOld = $manufacturingDate->diffInYears(Carbon::now());

        if ($yearsOld > 20) {
            return response()->json([
                'error' => 'Equipment older than 20 years may not be reliable',
                'manufacturing_date' => $request->manufacturing_date,
                'age_years' => $yearsOld
            ], 400);
        }

        return $next($request);
    }
}
