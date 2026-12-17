<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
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
            if (app(NotificationService::class)->isChannelEnabled('account.password_reset_requested', 'email')) {
                Password::sendResetLink(['email' => $email]);
            }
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
            'password' => ['required', 'string', PasswordRule::min(8)->mixedCase()->numbers()->symbols(), 'confirmed'],
        ]);
        $validated['email'] = Str::lower(trim($validated['email']));

        $status = Password::reset(
            $validated,
            function (User $user, #[\SensitiveParameter] string $password) use ($request): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                $user->tokens()->delete();
                DB::table('user_onboarding_steps')->where('user_id', $user->id)->where('step_key', 'password_changed')->update([
                    'status' => 'done',
                    'completed_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('audit_events')->insert([
                    'actor_id' => $user->id,
                    'action' => 'auth.password_reset',
                    'resource_type' => 'user',
                    'resource_id' => (string) $user->id,
                    'purpose' => 'Reset account password',
                    'ip_address' => $request->ip(),
                    'trace_id' => $request->header('X-Trace-Id'),
                    'created_at' => now(),
                ]);
                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'message' => 'The reset token is invalid or expired. Request a new password reset email.',
            ], 422);
        }

        $user = User::query()->where('email', $validated['email'])->first();
        if ($user?->status === 'pending_verification') {
            $onboardingToken = $user->createToken('staff-onboarding', ['onboarding'])->plainTextToken;

            return response()->json([
                'message' => $user->mfa_required
                    ? 'Password set. Connect and verify your authenticator before administrator approval.'
                    : 'Password set. Your account is waiting for administrator approval.',
                'data' => [
                    'token_type' => 'Bearer',
                    'access_token' => $onboardingToken,
                    'onboarding_only' => true,
                    'mfa_required' => (bool) $user->mfa_required,
                ],
            ]);
        }

        return response()->json([
            'message' => 'Your password has been reset. Please sign in with your new password.',
        ]);
    }
}
