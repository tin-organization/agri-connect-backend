<?php
namespace App\Http\Controllers;

use App\Models\CartItem;
use Illuminate\Http\Request;

class CartController extends Controller
{
    public function addToCart(Request $request)
    {
        $request->validate([
            'produce_id' => 'required|exists:produce,id',
            'quantity' => 'required|integer|min:1'
        ]);

        $userId = auth()->id();

        $cartItem = CartItem::where('user_id', $userId)
            ->where('produce_id', $request->produce_id)
            ->first();

        if ($cartItem) {
            $cartItem->quantity += $request->quantity;
            $cartItem->save();
        } else {
            CartItem::create([
                'user_id' => $userId,
                'produce_id' => $request->produce_id,
                'quantity' => $request->quantity
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Added to cart'
        ]);
    }

    public function getCart()
    {
        $cart = CartItem::with('produce')
            ->where('user_id', auth()->id())
            ->get();

        return response()->json($cart);
    }
}