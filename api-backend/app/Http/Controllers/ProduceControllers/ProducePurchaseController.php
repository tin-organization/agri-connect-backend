<?php

namespace App\Http\Controllers\ProduceControllers; 

use App\Models\Produce;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ProducePurchaseController extends Controller
{
    /**
     * Purchase produce.
     */
    public function purchase(Request $request, Produce $produce): JsonResponse
    {
        try {
            DB::beginTransaction();

            $requestedQuantity = $request->input('quantity', 1);

            // Decrease available units (middleware already ensured availability)
            $produce->decreaseUnits($requestedQuantity);

            // Here you would typically create an order record, process payment, etc.
            // For now, we'll just return a success response

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Purchase successful',
                'data' => [
                    'produce' => $produce->fresh(),
                    'quantity' => $requestedQuantity,
                    'total_price' => $produce->price * $requestedQuantity
                ]
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'error' => 'Purchase failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get purchase history for authenticated user.
     */
    public function purchaseHistory(Request $request): JsonResponse
    {
        try {
            // This would typically query an orders table
            // For now, returning a placeholder response
            return response()->json([
                'success' => true,
                'message' => 'Purchase history endpoint',
                'data' => []
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch purchase history',
                'message' => $e->getMessage()
            ], 500);
        }
    }
}
