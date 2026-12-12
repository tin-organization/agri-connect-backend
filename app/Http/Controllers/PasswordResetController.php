<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/** Password reset for the JWT API (BE-1.8). The email links to the frontend's /reset-password page. */
class PasswordResetController extends Controller
{
    private const LINK_SENT = 'If an account exists for this email, we have sent a password reset link.';

    private const INVALID_LINK = 'This reset link is invalid or has expired';

    /**
     * POST /forgot-password. Always the same 200 response, whether or not the
     * email has an account (or the broker throttled it), so it can't be used to find accounts.
     */
    public function sendLink(ForgotPasswordRequest $request)
    {
        try {
            Password::sendResetLink($request->only('email'));
        } catch (\Throwable $e) {
            // Mail failures are logged, not shown, so the response stays the same for every email.
            Log::error('Password reset email could not be sent', ['exception' => $e]);
        }

        return response()->json(['success' => true, 'message' => self::LINK_SENT]);
    }

    /**
     * POST /reset-password. On success the user logs in again with the new password (decision Q9);
     * tokens issued before the reset stop working (decision Q8, see UserJWTMiddleware).
     */
    public function reset(ResetPasswordRequest $request)
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'password_changed_at' => now(),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            // Unknown email and bad/expired token get the same message.
            return response()->json([
                'success' => false,
                'error' => self::INVALID_LINK,
                'message' => self::INVALID_LINK,
                'errors' => ['token' => [self::INVALID_LINK]],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Your password has been changed. Please log in with your new password.',
        ]);
    }
}
