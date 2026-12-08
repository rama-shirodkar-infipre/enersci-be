<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

class PasswordRecoveryController extends Controller
{
    /** Email a password reset token without revealing whether the account exists. */
    public function sendResetToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);
        $email = Str::lower(trim($validated['email']));

        try {
            Password::sendResetLink(['email' => $email]);
        } catch (Throwable $exception) {
            Log::warning('A password reset email could not be sent.', [
                'exception_type' => $exception::class,
            ]);
        }

        return response()->json([
            'message' => 'If an account uses this email address, a password reset email will be sent.',
        ], 202);
    }

    /** Save a new password using the token sent by email and revoke old API tokens. */
    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);
        $validated['email'] = Str::lower(trim($validated['email']));

        $status = Password::reset(
            $validated,
            function (User $user, #[\SensitiveParameter] string $password): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                $user->tokens()->delete();
                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'message' => 'The reset token is invalid or expired. Request a new password reset email.',
            ], 422);
        }

        return response()->json([
            'message' => 'Your password has been reset. Please sign in with your new password.',
        ]);
    }
}
