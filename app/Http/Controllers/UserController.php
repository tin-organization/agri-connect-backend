<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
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
        return response()->json([
            'message' => 'Login successful',
            'token'   => $token,
            'user'    => new UserPrivateResource($user)
        ], 200);
    }

    // Get Profile
    public function profile()
    {
        return response()->json(new UserPrivateResource(auth()->user()));
    }

    // Update profile
    public function updateProfile(UpdateProfileRequest $request)
    {
        $user = auth()->user();
        $data = $request->validated();

        if (array_key_exists('location', $data)) {
            $user->location = $data['location'];
        }

        // Only present when the user had no NID yet (see UpdateProfileRequest). Stored encrypted.
        if (isset($data['nid'])) {
            $user->setNid($data['nid']);
        }

        $user->save();

        return response()->json([
            'message' => 'Profile updated successfully',
            'user' => new UserPrivateResource($user),
        ]);
    }

    
    
    //logout
    public function logout()
    {
        auth()->logout();
        return response()->json(['message' => 'Logged out successfully']);
    }
}
