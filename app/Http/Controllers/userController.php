<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use App\Models\User;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

class UserController extends Controller
{
    // Register
    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name'     => 'required|string|max:255',
            'email'    => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:6',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = User::create([
            'name'     => $request->name,
            'email'    => $request->email,
            'password' => Hash::make($request->password),
        ]);

        $token = JWTAuth::fromUser($user);
        $user->update([
            'jwt_token' => $token,
        ]);

        return response()->json([
            'message' => 'User registered successfully',
            'user'    => $user,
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
            'user'    => $user
        ], 200);
    }

    // Get Profile
    public function profile()
    {
        return response()->json(auth()->user());
    }

    // Update profile
    public function updateProfile(Request $request)
    {
        $user = auth()->user();

        $validator = validator::make($request->all(), [
            'phone' => 'nullable|string|max:255',
            'location' => 'nullable|string|max:500',
            'nid' => 'nullable|string|max:25',
            'profile_picture_url' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
        ]);

        if($validator->fails()) {
            return response()->json($validator->errors(),422);
        }

        // Profile Picture persing if given
        if($request->hasFile('profile_picture_url')) {
            $user->profile_picture_url = $request->file('profile_picture_url')->store('profile_pictures', 'public');
        }

        // Update other fields
        $user->update([
            'phone' => $request->input('phone', $user->phone),
            'nid' => $request->input('nid', $user->nid),
            'location' => $request->input('location', $user->location),
            'profile_picture_url' => $profilePicturePath ?? $user->profile_picture_path,
        ]);

        return response()->json([
            'message' => 'Profile updated successfully',
            'user' => $user,
        ]);
    }

    
    
    //logout
    public function logout()
    {
        auth()->logout();
        return response()->json(['message' => 'Logged out successfully']);
    }
}
