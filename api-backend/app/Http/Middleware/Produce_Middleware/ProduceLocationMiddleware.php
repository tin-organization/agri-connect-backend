<?php

namespace App\Http\Middleware\Produce_Middleware;


use App\Models\Produce;
use Closure;
use Illuminate\Http\Request;

class ProduceLocationMiddleware
{
    /**
     * Handle an incoming request.
     * Ensures user can access produce from their location or nearby areas.
     */
    public function handle(Request $request, Closure $next)
    {
        $user = auth()->user();
        
        // If accessing specific produce
        $produceId = $request->route('produce') ?? $request->route('id');
        
        if ($produceId) {
            $produce = Produce::find($produceId);
            
            if (!$produce) {
                return response()->json(['error' => 'Produce not found'], 404);
            }

            // Check if user can access this produce based on location
            if (!$this->canAccessLocation($user->location, $produce->location)) {
                return response()->json([
                    'error' => 'This produce is not available in your area',
                    'produce_location' => $produce->location,
                    'your_location' => $user->location
                ], 403);
            }

            $request->merge(['produce_model' => $produce]);
        }

        // If listing produce, filter by accessible locations
        if ($request->isMethod('GET') && !$produceId) {
            $request->merge(['user_location' => $user->location]);
        }

        return $next($request);
    }

    /**
     * Check if user can access produce from a specific location.
     * You can implement distance calculation or area matching here.
     */
    private function canAccessLocation($userLocation, $produceLocation)
    {
        // Simple implementation - same city/area
        $userArea = strtolower(trim($userLocation));
        $produceArea = strtolower(trim($produceLocation));

        // Check if locations match or are nearby
        if ($userArea === $produceArea) {
            return true;
        }

        // Check if they're in the same district (example for Bangladesh)
        $userDistrict = $this->extractDistrict($userArea);
        $produceDistrict = $this->extractDistrict($produceArea);

        return $userDistrict === $produceDistrict;
    }

    /**
     * Extract district from location string.
     */
    private function extractDistrict($location)
    {
        // Simple extraction - you can make this more sophisticated
        $districts = ['dhaka', 'chittagong', 'sylhet', 'rajshahi', 'khulna', 'barisal'];
        
        foreach ($districts as $district) {
            if (strpos($location, $district) !== false) {
                return $district;
            }
        }
        
        return $location;
    }
}