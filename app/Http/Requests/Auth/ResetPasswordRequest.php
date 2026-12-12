<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\ApiFormRequest;

class ResetPasswordRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'token' => 'required|string',
            'email' => 'required|string|email|max:255',
            // Same minimum as RegisterRequest
            'password' => 'required|string|min:8|confirmed',
        ];
    }

    public function messages(): array
    {
        return [
            'token.required' => 'This reset link is invalid or has expired',
            'email.required' => 'Please enter your email address',
            'email.email' => 'Please enter a valid email address',
            'password.required' => 'Please enter a new password',
            'password.min' => 'The password must be at least 8 characters',
            'password.confirmed' => 'The passwords do not match',
        ];
    }
}
