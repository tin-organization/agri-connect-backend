<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserPrivateResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

class UserController extends Controller
{
    // Register
    public function register(RegisterRequest $request)
    {
        $user = User::create([
            'name'     => $request->name,
            'email'    => $request->email,
            'password' => Hash::make($request->password),
        ]);

        $token = JWTAuth::fromUser($user);


        return response()->json([
            'message' => 'User registered successfully',
            'user'    => new UserPrivateResource($user),
            'token'   => $token
        ], 201);
    }

    // Login
    public function login(Request $request)
    {
        $credentials = $request->only('email', 'password');

        if (!$token = JWTAuth::attempt($credentials)) {
            return response()->json(['error' => 'Invalid Credentials'], 401);
        }

        $user = auth()->user();

        // Decision MOD4 (BE-5.1): suspended accounts cannot log in; old tokens are refused by UserJWTMiddleware.
        if ($user->isSuspended()) {
            return response()->json([
                'success' => false,
                'error' => 'Your account has been suspended.',
                'message' => 'Your account has been suspended.',
                'code' => 'ACCOUNT_SUSPENDED',
            ], 403);
        }

        return response()->json([
            'message' => 'Login successful',
            'token'   => $token,
            'user'    => new UserPrivateResource($user)
        ], 200);
    }

    // Profile endpoints: ProfileController

    //logout
    public function logout()
    {
        auth()->logout();
        return response()->json(['message' => 'Logged out successfully']);
    }
}
