<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\CartItem;
use Illuminate\Http\Request;

class OrderController extends Controller
{

    public function checkout(Request $request)
    {

        $user = auth()->user();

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

            'total_price' => $request->total_price
        ]);

        foreach ($request->items as $item) {

            OrderItem::create([
                'order_id' => $order->id,
                'produce_id' => $item['produce_id'],
                'quantity' => $item['quantity'],
                'price' => $item['price']
            ]);

        }

        // clear cart after order
        CartItem::where('user_id', $user->id)->delete();

        return response()->json([
            "message" => "Order placed successfully"
        ]);

    }
}