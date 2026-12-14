<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ModulePermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class AdminAccountController extends Controller
{
    /** Create the first Admin using a one-time deployment secret. */
    public function bootstrap(Request $request): JsonResponse
    {
        $bootstrapToken = (string) config('services.admin_bootstrap.token');
        $providedToken = (string) $request->header('X-Admin-Bootstrap-Token');

        if (strlen($bootstrapToken) < 32 || $providedToken === '' || ! hash_equals($bootstrapToken, $providedToken)) {
            return response()->json(['message' => 'Admin bootstrap is unavailable or the bootstrap token is invalid.'], 403);
        }

        $validated = $this->validateAccount($request);

        try {
            $user = DB::transaction(function () use ($validated, $request): User {
                $role = DB::table('roles')->where('code', 'admin')->where('is_active', true)->lockForUpdate()->first();
                if (! $role) {
                    throw new RuntimeException('The Admin role is missing or inactive.');
                }

                if ($this->firstAdminExists((int) $role->id)) {
                    throw new RuntimeException('The first Admin has already been created.');
                }

                $user = $this->createAccount($validated);
                $this->assignRole((int) $user->id, (int) $role->id, null);
                $this->recordAudit(null, 'admin.first_account_created', (int) $user->id, $request->ip());

                return $user;
            });
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        $plainTextToken = $user->createToken('initial-admin-bootstrap')->plainTextToken;

        return response()->json([
            'message' => 'Initial Admin account created. Remove ADMIN_BOOTSTRAP_TOKEN from the server configuration.',
            'data' => [
                'token_type' => 'Bearer',
                'access_token' => $plainTextToken,
                'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone],
                'role' => 'admin',
            ],
        ], 201);
    }

    /** Create another Admin account. */
    public function createAdmin(Request $request): JsonResponse
    {
        return $this->createAssignedAccount($request, 'admin');
    }

    /** Create a Patient Coordinator account using the existing clinical_coordinator role. */
    public function createCoordinator(Request $request): JsonResponse
    {
        return $this->createAssignedAccount($request, 'clinical_coordinator');
    }

    /** List the fixed, active roles that administrators may assign to accounts. */
    public function roles(Request $request): JsonResponse
    {
        if (! app(ModulePermissionService::class)->isAdministrator((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $roles = DB::table('roles')->where('is_active', true)->orderBy('id')->get(['id', 'code', 'name', 'description', 'scope']);

        return response()->json(['data' => $roles]);
    }

    /** @return array{name: string, email?: string|null, phone?: string|null, password: string} */
    private function validateAccount(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['nullable', 'required_without:phone', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'required_without:email', 'regex:/^\+[1-9]\d{7,14}$/', 'unique:users,phone'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        if (isset($validated['email'])) {
            $validated['email'] = Str::lower(trim($validated['email']));
        }

        return $validated;
    }

    /** Create and assign a fixed role account after checking the caller is an Admin. */
    private function createAssignedAccount(Request $request, string $roleCode): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $this->validateAccount($request);
        $role = DB::table('roles')->where('code', $roleCode)->where('is_active', true)->first();
        if (! $role) {
            return response()->json(['message' => 'The requested role is missing or inactive.'], 409);
        }

        $user = DB::transaction(function () use ($validated, $adminId, $role, $request): User {
            $user = $this->createAccount($validated);
            $this->assignRole((int) $user->id, (int) $role->id, $adminId);
            $this->recordAudit($adminId, 'admin.account_created', (int) $user->id, $request->ip(), ['role' => $role->code]);

            return $user;
        });

        return response()->json([
            'message' => 'Account created and role assigned.',
            'data' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'status' => $user->status],
            'role' => $role->code,
        ], 201);
    }

    /** @param array{name: string, email?: string|null, phone?: string|null, password: string} $values */
    private function createAccount(array $values): User
    {
        return User::query()->create([
            'name' => $values['name'],
            'email' => $values['email'] ?? null,
            'phone' => $values['phone'] ?? null,
            'password' => $values['password'],
            'status' => 'active',
        ]);
    }

    private function assignRole(int $userId, int $roleId, ?int $adminId): void
    {
        DB::table('role_assignments')->insert([
            'user_id' => $userId,
            'role_id' => $roleId,
            'assigned_by' => $adminId,
            'starts_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed>|null $details */
    private function recordAudit(?int $actorId, string $action, int $userId, ?string $ipAddress, ?array $details = null): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'resource_type' => 'user',
            'resource_id' => (string) $userId,
            'purpose' => 'Provision application account',
            'ip_address' => $ipAddress,
            'details' => $details === null ? null : json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    private function isAdmin(int $userId): bool
    {
        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', 2)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function firstAdminExists(int $roleId): bool
    {
        return DB::table('role_assignments')
            ->join('users', 'users.id', '=', 'role_assignments.user_id')
            ->where('role_assignments.role_id', $roleId)
            ->exists();
    }
}
