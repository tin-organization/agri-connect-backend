<?php

namespace App\Http\Middleware\Produce_Middleware;


use App\Models\Produce;
use Closure;
use Illuminate\Http\Request;

class ProduceAvailabilityMiddleware
{
    /**
     * Handle an incoming request.
     * Ensures produce is available before allowing purchase/booking operations.
     */
    public function handle(Request $request, Closure $next)
    {
        $produceId = $request->route('produce') ?? $request->route('id');
        $requestedQuantity = $request->input('quantity', 1);

        if (!$produceId) {
            return response()->json(['error' => 'Produce ID required'], 400);
        }

        $produce = Produce::find($produceId);

        if (!$produce) {
            return response()->json(['error' => 'Produce not found'], 404);
        }

        // Check if produce is available
        if (!$produce->isAvailable()) {
            return response()->json([
                'error' => 'This produce is out of stock',
                'available_units' => $produce->available_units_left
            ], 409);
        }

        // Check if requested quantity is available
        if ($produce->available_units_left < $requestedQuantity) {
            return response()->json([
                'error' => 'Insufficient stock. Only ' . $produce->available_units_left . ' units available',
                'available_units' => $produce->available_units_left,
                'requested_quantity' => $requestedQuantity
            ], 409);
        }

        // Add produce to request
        $request->merge(['produce_model' => $produce]);

        return $next($request);
    }
}