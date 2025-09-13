<?php

namespace App\Http\Middleware\Produce_Middleware;


use App\Models\Produce;
use Closure;
use Illuminate\Http\Request;

class ProduceOwnershipMiddleware
{
    /**
     * Handle an incoming request.
     * Ensures the authenticated user owns the produce they're trying to modify.
     */
    public function handle(Request $request, Closure $next)
    {
        // Get produce ID from route parameter
        $produceId = $request->route('produce') ?? $request->route('id');
        
        if (!$produceId) {
            return response()->json(['error' => 'Produce ID not found'], 400);
        }

        $produce = Produce::find($produceId);

        if (!$produce) {
            return response()->json(['error' => 'Produce not found'], 404);
        }

        // Check if the authenticated user owns this produce
        if ($produce->user_id !== auth()->id()) {
            return response()->json([
                'error' => 'Unauthorized. You can only modify your own produce.'
            ], 403);
        }

        // Add produce to request for easy access in controller
        $request->merge(['produce_model' => $produce]);

        return $next($request);
    }
}