<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /** Create a patient account and return its API token. */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['nullable', 'required_without:phone', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'required_without:email', 'regex:/^\+[1-9]\d{7,14}$/', 'unique:users,phone'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $user = DB::transaction(function () use ($validated): User {
            $user = User::create([
                'name' => $validated['name'],
                'email' => isset($validated['email']) ? Str::lower(trim($validated['email'])) : null,
                'phone' => $validated['phone'] ?? null,
                'password' => $validated['password'],
                'status' => 'active',
            ]);

            // Public registration can only assign the Patient role (fixed role ID 3).
            DB::table('role_assignments')->insert([
                'user_id' => $user->id,
                'role_id' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $user;
        });

        return $this->tokenResponse($user, $validated['device_name'] ?? 'mobile-or-web', 201);
    }

    /** Verify credentials and issue a new API token. */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $identifier = trim($validated['identifier']);
        $user = User::query()
            ->where('email', Str::lower($identifier))
            ->orWhere('phone', $identifier)
            ->first();

        if (! $user || ! Hash::check($validated['password'], $user->password) || $user->status !== 'active') {
            if ($user && Hash::check($validated['password'], $user->password) && $user->status === 'pending_verification') {
                $passwordStepDone = DB::table('user_onboarding_steps')
                    ->where('user_id', $user->id)
                    ->where('step_key', 'password_changed')
                    ->where('status', 'done')
                    ->exists();
                if ($passwordStepDone) {
                    return $this->tokenResponse($user, $validated['device_name'] ?? 'onboarding', 200, ['onboarding']);
                }
            }

            return response()->json([
                'message' => 'The provided credentials are incorrect.',
            ], 401);
        }

        return $this->tokenResponse($user, $validated['device_name'] ?? 'mobile-or-web');
    }

    /** Return the signed-in user's basic profile and assigned roles. */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $roles = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $user->id)
            ->where(function ($query): void {
                $query->whereNull('role_assignments.ends_at')
                    ->orWhere('role_assignments.ends_at', '>', now());
            })
            ->select('roles.id', 'roles.code', 'roles.name')
            ->get();

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'roles' => $roles,
            ],
        ]);
    }

    /** Revoke only the token used for this request. */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function completeOnboardingMfa(Request $request): JsonResponse
    {
        $request->validate(['enabled' => ['required', 'accepted']]);
        $user = $request->user();
        if ($user->status !== 'pending_verification') {
            return response()->json(['message' => 'MFA onboarding confirmation is only available to invited users.'], 409);
        }

        $passwordStepDone = DB::table('user_onboarding_steps')
            ->where('user_id', $user->id)
            ->where('step_key', 'password_changed')
            ->where('status', 'done')
            ->exists();
        if (! $passwordStepDone) {
            return response()->json(['message' => 'Set your password before confirming MFA setup.'], 409);
        }

        DB::table('user_onboarding_steps')->where('user_id', $user->id)->where('step_key', 'mfa_enabled')->update([
            'status' => 'done',
            'completed_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('audit_events')->insert([
            'actor_id' => $user->id,
            'action' => 'user.onboarding_mfa_enabled',
            'resource_type' => 'user',
            'resource_id' => (string) $user->id,
            'purpose' => 'Complete account onboarding',
            'ip_address' => $request->ip(),
            'trace_id' => $request->header('X-Trace-Id'),
            'created_at' => now(),
        ]);
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'MFA onboarding step recorded. Your account will remain pending until an administrator approves it.']);
    }

    private function tokenResponse(User $user, string $deviceName, int $status = 200, array $abilities = ['*']): JsonResponse
    {
        $token = $user->createToken($deviceName, $abilities)->plainTextToken;
        $roles = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $user->id)
            ->where('roles.is_active', true)
            ->where(function ($query): void {
                $query->whereNull('role_assignments.starts_at')
                    ->orWhere('role_assignments.starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('role_assignments.ends_at')
                    ->orWhere('role_assignments.ends_at', '>', now());
            })
            ->select('roles.id', 'roles.code', 'roles.name')
            ->distinct()
            ->orderBy('roles.id')
            ->get();

        return response()->json([
            'data' => [
                'token_type' => 'Bearer',
                'access_token' => $token,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'current_role' => $roles->first()?->code,
                    'roles' => $roles,
                    'onboarding_only' => in_array('onboarding', $abilities, true),
                    'timeline' => $this->onboardingTimeline((int) $user->id, (string) $user->status),
                ],
            ],
        ], $status);
    }

    /** @return list<array{step: string, label: string, status: string, completed_at: ?string, details: mixed}> */
    private function onboardingTimeline(int $userId, string $status): array
    {
        $isStaff = DB::table('role_assignments')->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $userId)->whereNotIn('roles.code', ['patient'])->exists();
        if (! $isStaff) {
            return [];
        }
        $labels = [
            'invitation_sent' => 'Admin created user and sent invitation',
            'password_changed' => 'User set password from email',
            'mfa_enabled' => 'User enabled MFA',
            'admin_approved' => 'Admin approved user details',
            'user_verified' => 'User verified',
            'platform_access' => 'User can access the platform',
        ];
        $rows = DB::table('user_onboarding_steps')->where('user_id', $userId)->get()->keyBy('step_key');

        return collect($labels)->map(function (string $label, string $step) use ($rows, $status): array {
            $row = $rows->get($step);
            $done = $row?->status === 'done' || ($step === 'platform_access' && $status === 'active');

            return ['step' => $step, 'label' => $label, 'status' => $done ? 'done' : 'pending', 'completed_at' => $row?->completed_at, 'details' => $row && $row->details ? json_decode($row->details, true) : null];
        })->values()->all();
    }
}
