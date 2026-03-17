<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\CartItem;
use App\Models\Produce;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function checkout(Request $request)
    {
        $user = auth()->user();

        $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|email|max:255',
            'phone' => 'required|string|max:20',
            'city' => 'required|string|max:100',
            'state' => 'required|string|max:100',
            'zip' => 'required|string|max:20',
            'description' => 'nullable|string',
            'shipping_method' => 'required|string',
            'shipping_cost' => 'required|numeric',
            'items' => 'required|array|min:1',
            'items.*.produce_id' => 'required|integer|exists:produce,id',
            'items.*.quantity' => 'required|integer|min:1'
        ]);

        DB::beginTransaction();

        try {

            $totalPrice = 0;

            foreach ($request->items as $item) {

                $produce = Produce::findOrFail($item['produce_id']);

                // CHECK STOCK
                if ($produce->available_units_left < $item['quantity']) {

                    return response()->json([
                        "message" => "Only {$produce->available_units_left} {$produce->unit} available for {$produce->title}"
                    ], 400);

                }

                $totalPrice += $produce->price * $item['quantity'];
            }

            // ADD SHIPPING
            $totalPrice += $request->shipping_cost;

            // CREATE ORDER
            $order = Order::create([
                'user_id' => $user->id,

                'first_name' => $request->first_name,
                'last_name' => $request->last_name,
                'email' => $request->email,
                'phone' => $request->phone,

                'city' => $request->city,
                'state' => $request->state,
                'zip' => $request->zip,

                'description' => $request->description,

                'shipping_method' => $request->shipping_method,
                'shipping_cost' => $request->shipping_cost,

                'total_price' => $totalPrice
            ]);

            foreach ($request->items as $item) {

                $produce = Produce::findOrFail($item['produce_id']);

                OrderItem::create([
                    'order_id' => $order->id,
                    'produce_id' => $produce->id,
                    'quantity' => $item['quantity'],
                    'price' => $produce->price
                ]);

                // DECREASE STOCK
                $produce->decrement('available_units_left', $item['quantity']);
            }

            // CLEAR CART
            CartItem::where('user_id', $user->id)->delete();

            DB::commit();

            return response()->json([
                "message" => "Order placed successfully"
            ]);

        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                "message" => "Order failed",
                "error" => $e->getMessage()
            ], 500);
        }
    }
}