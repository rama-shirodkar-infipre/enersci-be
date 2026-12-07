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

    private function tokenResponse(User $user, string $deviceName, int $status = 200): JsonResponse
    {
        $token = $user->createToken($deviceName)->plainTextToken;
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
                ],
            ],
        ], $status);
    }
}
